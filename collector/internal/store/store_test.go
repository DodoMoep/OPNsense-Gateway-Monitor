package store

import (
	"context"
	"fmt"
	"math/rand/v2"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func open(t *testing.T, dir string) *Store {
	t.Helper()
	s, err := Open(context.Background(), filepath.Join(dir, "collector.db"))
	if err != nil {
		t.Fatal(err)
	}
	return s
}

// rec builds a record with incompressible padding so buffer sizes are realistic.
func rec(id string, fw int64, at time.Time, size int) Record {
	rng := rand.New(rand.NewPCG(uint64(len(id)), uint64(size)+uint64(id[len(id)-1])))
	var pad strings.Builder
	for i := 0; i < size; i++ {
		pad.WriteByte(byte('a' + rng.IntN(26)))
	}
	return Record{RecordID: id, FirewallID: fw, Kind: "gateway_status", ObservedAt: at, Body: []byte(`{"record_id":"` + id + `","pad":"` + pad.String() + `"}`)}
}

func seqIDs() func() string {
	n := 0
	return func() string { n++; return fmt.Sprintf("batch-%d", n) }
}

func TestQueueBatchAckAndPersistence(t *testing.T) {
	ctx := context.Background()
	dir := t.TempDir()
	s := open(t, dir)
	now := time.Date(2026, 12, 9, 8, 0, 0, 0, time.UTC)
	if err := s.Enqueue(ctx, []Record{rec("a", 1, now, 10), rec("b", 1, now.Add(time.Second), 10), rec("a", 1, now, 10)}); err != nil {
		t.Fatal(err)
	}
	ids := seqIDs()
	b, err := s.NextBatch(ctx, ids, 10, nil)
	if err != nil || b == nil || len(b.Records) != 2 || b.ID != "batch-1" {
		t.Fatalf("batch %+v err %v", b, err)
	}

	// Lost acknowledgement + restart: the same batch id is sent again.
	if err := s.Fail(ctx, b.ID, "connection reset", now.Add(-time.Second)); err != nil {
		t.Fatal(err)
	}
	s.Close()
	s = open(t, dir)
	defer s.Close()
	again, err := s.NextBatch(ctx, ids, 10, nil)
	if err != nil || again.ID != "batch-1" || len(again.Records) != 2 || again.Attempts != 1 {
		t.Fatalf("resend %+v err %v", again, err)
	}
	if string(again.Records[0].Body) != string(rec("a", 1, now, 10).Body) {
		t.Fatal("body changed after restart")
	}
	if err := s.Ack(ctx, again.ID); err != nil {
		t.Fatal(err)
	}
	st, _ := s.Stats(ctx)
	if st.PendingRecords != 0 || st.LastSyncAt == nil {
		t.Fatalf("stats %+v", st)
	}
	if b, _ := s.NextBatch(ctx, ids, 10, nil); b != nil {
		t.Fatal("expected empty queue")
	}
}

func TestBufferLimitsRecordGaps(t *testing.T) {
	ctx := context.Background()
	s := open(t, t.TempDir())
	defer s.Close()
	now := time.Date(2026, 12, 9, 8, 0, 0, 0, time.UTC)
	s.SetClock(func() time.Time { return now })
	var recs []Record
	for i := 0; i < 300; i++ {
		recs = append(recs, rec(fmt.Sprintf("r%d", i), 7, now.Add(time.Duration(i)*time.Second), 2000))
	}
	recs = append(recs, rec("old", 7, now.Add(-40*24*time.Hour), 10))
	if err := s.Enqueue(ctx, recs); err != nil {
		t.Fatal(err)
	}
	dropped, err := s.EnforceLimits(ctx, 20_000, 30*24*time.Hour, "buffer_limit")
	if err != nil || dropped == 0 {
		t.Fatalf("dropped %d err %v", dropped, err)
	}
	gaps, _ := s.UnreportedGaps(ctx, 10)
	if len(gaps) < 2 {
		t.Fatalf("expected gaps for max_age and buffer limit, got %+v", gaps)
	}
	reasons := map[string]bool{}
	for _, g := range gaps {
		reasons[g.Reason] = true
		if g.FirewallID == nil || *g.FirewallID != 7 {
			t.Fatal("gap without firewall")
		}
	}
	if !reasons["max_age"] || !reasons["buffer_limit"] {
		t.Fatalf("reasons %v", reasons)
	}
	st, _ := s.Stats(ctx)
	if st.BufferBytes > 20_000 {
		t.Fatalf("buffer still too large: %d", st.BufferBytes)
	}
	_ = s.MarkGapsReported(ctx, []int64{gaps[0].ID})
	left, _ := s.UnreportedGaps(ctx, 10)
	if len(left) != len(gaps)-1 {
		t.Fatal("gap not marked reported")
	}
}

func TestLogWindowCommitIsAtomicAndWatermarkMonotonic(t *testing.T) {
	ctx := context.Background()
	s := open(t, t.TempDir())
	defer s.Close()
	r := rec("log1", 3, time.Now(), 5)
	if err := s.CommitLogWindow(ctx, &r, 3, "log:gateways:ALERT", "2026-12-09T07:57:30", map[string]string{"fp1": "2026-12-09T07:57:30"}); err != nil {
		t.Fatal(err)
	}
	if err := s.CommitLogWindow(ctx, nil, 3, "log:gateways:ALERT", "2026-12-09T06:00:00", nil); err != nil {
		t.Fatal(err)
	}
	w, _ := s.Watermark(ctx, 3, "log:gateways:ALERT")
	if w != "2026-12-09T07:57:30" {
		t.Fatalf("watermark moved backwards: %s", w)
	}
	known, _ := s.KnownFingerprints(ctx, 3, []string{"fp1", "fp2"})
	if !known["fp1"] || known["fp2"] {
		t.Fatalf("known %v", known)
	}
	_ = s.PruneFingerprints(ctx, 3, "2026-12-10T00:00:00")
	known, _ = s.KnownFingerprints(ctx, 3, []string{"fp1"})
	if known["fp1"] {
		t.Fatal("prune failed")
	}
}

func TestKVPollStateReimportsAndBackup(t *testing.T) {
	ctx := context.Background()
	dir := t.TempDir()
	s := open(t, dir)
	defer s.Close()
	if err := s.Put(ctx, "k", []byte("v")); err != nil {
		t.Fatal(err)
	}
	if v, _ := s.Get(ctx, "k"); string(v) != "v" {
		t.Fatal("kv")
	}
	if v, _ := s.Get(ctx, "missing"); v != nil {
		t.Fatal("missing key")
	}
	if err := s.EnqueueWithPollState(ctx, rec("p1", 1, time.Now(), 5), "routes", "h1", true); err != nil {
		t.Fatal(err)
	}
	if h, full, _ := s.PollState(ctx, 1, "routes"); h != "h1" || full.IsZero() {
		t.Fatal("poll state")
	}
	_ = s.MarkReimportDone(ctx, "r1:gateways", 1)
	if done, _ := s.ReimportDone(ctx, "r1:gateways"); !done {
		t.Fatal("reimport")
	}
	if m, _ := s.UnreportedReimports(ctx); m["r1:gateways"] != 1 {
		t.Fatal("unreported reimports")
	}
	target := filepath.Join(dir, "backups", "copy.db")
	if err := s.Backup(ctx, target); err == nil {
		t.Fatal("backup into missing directory should fail")
	}
	target = filepath.Join(dir, "copy.db")
	if err := s.Backup(ctx, target); err != nil {
		t.Fatal(err)
	}
	copyStore, err := Open(ctx, target)
	if err != nil {
		t.Fatal(err)
	}
	defer copyStore.Close()
	if st, _ := copyStore.Stats(ctx); st.PendingRecords != 1 {
		t.Fatalf("backup content %+v", st)
	}
	if err := s.Healthy(ctx); err != nil {
		t.Fatal(err)
	}
	if err := s.Backup(ctx, "bad'path"); err == nil {
		t.Fatal("quote in path accepted")
	}
}

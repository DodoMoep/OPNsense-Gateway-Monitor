package logs

import (
	"context"
	"encoding/json"
	"os"
	"path/filepath"
	"testing"
	"time"

	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/opnsense"
)

func fixture(t *testing.T, rel string) []byte {
	t.Helper()
	b, err := os.ReadFile(filepath.Join("..", "..", "..", "test-fixtures", "opnsense", rel))
	if err != nil {
		t.Fatalf("fixture %s: %v", rel, err)
	}
	return b
}

func TestFingerprintMatchesSharedVectors(t *testing.T) {
	var vectors struct {
		Cases []struct {
			FirewallID int64  `json:"firewall_id"`
			LogType    string `json:"log_type"`
			Occurrence int    `json:"occurrence"`
			Row        Row    `json:"row"`
			Expected   string `json:"expected"`
		} `json:"cases"`
	}
	if err := json.Unmarshal(fixture(t, "synthetic/fingerprint-vectors.json"), &vectors); err != nil {
		t.Fatal(err)
	}
	if len(vectors.Cases) == 0 {
		t.Fatal("no vectors")
	}
	for i, c := range vectors.Cases {
		if got := Fingerprint(c.FirewallID, c.LogType, c.Row, c.Occurrence); got != c.Expected {
			t.Errorf("case %d: got %s want %s", i, got, c.Expected)
		}
	}
}

func pages(t *testing.T, files map[int]string, calls *[]int) PageFetcher {
	return func(_ context.Context, page int) opnsense.Result {
		*calls = append(*calls, page)
		name, ok := files[page]
		if !ok {
			return opnsense.Result{Payload: json.RawMessage(`{"rows":[],"total_rows":0}`)}
		}
		if name == "" {
			return opnsense.Result{ErrorClass: opnsense.ErrTimeout, Error: "timeout"}
		}
		return opnsense.Result{Payload: fixture(t, name), ObservedAt: time.Now()}
	}
}

func TestRealPagesHandleOpnsenseOverlap(t *testing.T) {
	var calls []int
	w := Fetch(context.Background(), pages(t, map[int]string{
		1: "real-26.7/logs-and-status/gateways_limit_100.json",
		2: "real-26.7/logs-and-status/gateways_page_2.json",
		3: "real-26.7/logs-and-status/gateways_page_3.json",
	}, &calls), 100, 3, "")
	if w.Failed() {
		t.Fatal(w.Error)
	}
	for _, a := range w.Anomalies {
		if a == "page_shift:2:1" {
			t.Fatal("expected single overlap on page 2 reported as anomaly")
		}
	}
	seen := map[string]bool{}
	for _, r := range w.Rows {
		k := BaseKey("", r)
		if seen[k] {
			t.Fatalf("duplicate row %s", k)
		}
		seen[k] = true
	}
	if len(w.Rows) < 290 || len(w.Rows) > 299 {
		t.Fatalf("unexpected row count %d", len(w.Rows))
	}
	if w.Newest != "2026-12-09T07:57:30" {
		t.Fatalf("newest %s", w.Newest)
	}
}

func TestStopsAtCutoffAndOnErrors(t *testing.T) {
	var calls []int
	w := Fetch(context.Background(), pages(t, map[int]string{1: "real-26.7/logs-and-status/gateways_limit_100.json"}, &calls), 100, 50, "2026-12-09T00:00:00")
	if !w.ReachedWatermark || len(calls) != 1 {
		t.Fatalf("watermark not reached: %+v calls=%v", w.ReachedWatermark, calls)
	}
	calls = nil
	w = Fetch(context.Background(), pages(t, map[int]string{1: "real-26.7/logs-and-status/gateways_limit_100.json", 2: ""}, &calls), 100, 5, "")
	if !w.Failed() || len(w.Rows) != 0 || w.ErrorClass != opnsense.ErrTimeout {
		t.Fatalf("expected failure without rows, got %+v", w)
	}
}

func TestIdenticalPagesDoNotLoop(t *testing.T) {
	var calls []int
	w := Fetch(context.Background(), func(_ context.Context, page int) opnsense.Result {
		calls = append(calls, page)
		return opnsense.Result{Payload: json.RawMessage(`{"rows":[{"timestamp":"2026-12-09T10:00:00","line":"a"},{"timestamp":"2026-12-09T09:59:59","line":"b"}],"total_rows":999}`)}
	}, 2, 100, "")
	if len(calls) != 2 || len(w.Anomalies) == 0 || w.Anomalies[0] != "identical_page:2" {
		t.Fatalf("calls=%v anomalies=%v", calls, w.Anomalies)
	}
}

func TestOccurrencesAndHelpers(t *testing.T) {
	rows := WithOccurrences([]Row{{Timestamp: "t", Line: "x"}, {Timestamp: "t", Line: "x"}, {Timestamp: "t", Line: "y"}})
	if rows[0].Occurrence != 1 || rows[1].Occurrence != 2 || rows[2].Occurrence != 1 {
		t.Fatalf("occurrences %+v", rows)
	}
	if SubtractSeconds("2026-12-09T07:57:30", 4500) != "2026-12-09T06:42:30" {
		t.Fatal("subtract")
	}
	if Normalize("2026-12-09 07:57:30.5") != "2026-12-09T07:57:30" || Normalize("x") != "" {
		t.Fatal("normalize")
	}
	w := Window{Oldest: "2026-12-09T09:00:00", ReachedEnd: true}
	if !w.HasGap("2026-12-01T00:00:00") || w.HasGap("2026-12-09T09:30:00") {
		t.Fatal("gap detection")
	}
}

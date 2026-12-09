// Package store is the persistent SQLite buffer of the collector (ADR-0006).
//
// Guarantees: every write runs in a transaction with synchronous=FULL, so a record is either
// durably queued or not at all; records are only deleted after the server acknowledged the
// batch; data dropped because of buffer limits is recorded as a gap and reported.
package store

import (
	"bytes"
	"compress/gzip"
	"context"
	"database/sql"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"sort"
	"strings"
	"time"

	"github.com/dodomoep/opnsense-gateway-monitor/collector/migrations"
	_ "modernc.org/sqlite" // pure-Go SQLite driver
)

// TimeFormat is used for all timestamps stored as TEXT (lexically sortable UTC).
const TimeFormat = "2006-01-02T15:04:05Z"

// Store wraps the database handle.
type Store struct {
	db   *sql.DB
	path string
	now  func() time.Time
}

// Open opens (and migrates) the database at path.
func Open(ctx context.Context, path string) (*Store, error) {
	dsn := "file:" + path + "?_pragma=journal_mode(WAL)&_pragma=synchronous(FULL)&_pragma=busy_timeout(10000)&_pragma=foreign_keys(1)&_txlock=immediate"
	db, err := sql.Open("sqlite", dsn)
	if err != nil {
		return nil, err
	}
	db.SetMaxOpenConns(1) // SQLite: a single writer connection avoids lock contention
	s := &Store{db: db, path: path, now: func() time.Time { return time.Now().UTC() }}
	if err := s.migrate(ctx); err != nil {
		db.Close()
		return nil, err
	}
	return s, nil
}

// SetClock overrides the time source (tests).
func (s *Store) SetClock(now func() time.Time) { s.now = now }

// Close closes the database.
func (s *Store) Close() error { return s.db.Close() }

// DB exposes the handle for diagnostics.
func (s *Store) DB() *sql.DB { return s.db }

func (s *Store) migrate(ctx context.Context) error {
	if _, err := s.db.ExecContext(ctx, `CREATE TABLE IF NOT EXISTS schema_migrations (name TEXT PRIMARY KEY, applied_at TEXT NOT NULL)`); err != nil {
		return err
	}
	entries, err := fs.ReadDir(migrations.FS, ".")
	if err != nil {
		return err
	}
	names := []string{}
	for _, e := range entries {
		if strings.HasSuffix(e.Name(), ".sql") {
			names = append(names, e.Name())
		}
	}
	sort.Strings(names)
	for _, name := range names {
		var exists int
		if err := s.db.QueryRowContext(ctx, `SELECT COUNT(*) FROM schema_migrations WHERE name = ?`, name).Scan(&exists); err != nil {
			return err
		}
		if exists > 0 {
			continue
		}
		body, err := fs.ReadFile(migrations.FS, name)
		if err != nil {
			return err
		}
		tx, err := s.db.BeginTx(ctx, nil)
		if err != nil {
			return err
		}
		if _, err := tx.ExecContext(ctx, string(body)); err != nil {
			tx.Rollback()
			return fmt.Errorf("migration %s: %w", name, err)
		}
		if _, err := tx.ExecContext(ctx, `INSERT INTO schema_migrations(name, applied_at) VALUES (?, ?)`, name, s.now().Format(TimeFormat)); err != nil {
			tx.Rollback()
			return err
		}
		if err := tx.Commit(); err != nil {
			return err
		}
	}
	return nil
}

// ---------------------------------------------------------------- key/value

// Put stores a value.
func (s *Store) Put(ctx context.Context, key string, value []byte) error {
	_, err := s.db.ExecContext(ctx, `INSERT INTO kv(key, value, updated_at) VALUES (?, ?, ?)
		ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at`, key, value, s.now().Format(TimeFormat))
	return err
}

// Get returns a value or nil when missing.
func (s *Store) Get(ctx context.Context, key string) ([]byte, error) {
	var v []byte
	err := s.db.QueryRowContext(ctx, `SELECT value FROM kv WHERE key = ?`, key).Scan(&v)
	if errors.Is(err, sql.ErrNoRows) {
		return nil, nil
	}
	return v, err
}

// ---------------------------------------------------------------- record queue

// Record is one queued observation envelope.
type Record struct {
	Seq        int64
	RecordID   string
	FirewallID int64
	Kind       string
	ObservedAt time.Time
	Body       []byte // uncompressed JSON envelope
}

// Enqueue durably stores records (single transaction). Duplicated record ids are ignored.
func (s *Store) Enqueue(ctx context.Context, recs []Record) error {
	tx, err := s.db.BeginTx(ctx, nil)
	if err != nil {
		return err
	}
	defer tx.Rollback()
	stmt, err := tx.PrepareContext(ctx, `INSERT OR IGNORE INTO records(record_id, firewall_id, kind, observed_at, body, size, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)`)
	if err != nil {
		return err
	}
	defer stmt.Close()
	now := s.now().Format(TimeFormat)
	for _, r := range recs {
		gz, err := compress(r.Body)
		if err != nil {
			return err
		}
		if _, err := stmt.ExecContext(ctx, r.RecordID, r.FirewallID, r.Kind, r.ObservedAt.UTC().Format(TimeFormat), gz, len(gz), now); err != nil {
			return err
		}
	}
	return tx.Commit()
}

// Batch is a set of records sent together.
type Batch struct {
	ID       string
	Records  []Record
	Attempts int
}

// NextBatch returns an existing unacknowledged batch (resend with the same id) or forms a new
// one from the oldest unbatched records. The batch id is persisted before sending.
func (s *Store) NextBatch(ctx context.Context, newID func() string, maxRecords int, exclude map[string]bool) (*Batch, error) {
	now := s.now().Format(TimeFormat)
	rows, err := s.db.QueryContext(ctx, `SELECT batch_id, attempts FROM batches WHERE next_attempt IS NULL OR next_attempt <= ? ORDER BY created_at, batch_id`, now)
	if err != nil {
		return nil, err
	}
	var id string
	var attempts int
	for rows.Next() {
		var bid string
		var a int
		if err := rows.Scan(&bid, &a); err != nil {
			rows.Close()
			return nil, err
		}
		if !exclude[bid] {
			id, attempts = bid, a
			break
		}
	}
	rows.Close()

	if id == "" {
		tx, err := s.db.BeginTx(ctx, nil)
		if err != nil {
			return nil, err
		}
		defer tx.Rollback()
		var count int
		if err := tx.QueryRowContext(ctx, `SELECT COUNT(*) FROM (SELECT seq FROM records WHERE batch_id IS NULL ORDER BY seq LIMIT ?)`, maxRecords).Scan(&count); err != nil {
			return nil, err
		}
		if count == 0 {
			return nil, nil
		}
		id = newID()
		if _, err := tx.ExecContext(ctx, `UPDATE records SET batch_id = ? WHERE seq IN (SELECT seq FROM records WHERE batch_id IS NULL ORDER BY seq LIMIT ?)`, id, maxRecords); err != nil {
			return nil, err
		}
		if _, err := tx.ExecContext(ctx, `INSERT INTO batches(batch_id, created_at, record_count) VALUES (?, ?, ?)`, id, now, count); err != nil {
			return nil, err
		}
		if err := tx.Commit(); err != nil {
			return nil, err
		}
	}

	b := &Batch{ID: id, Attempts: attempts}
	recRows, err := s.db.QueryContext(ctx, `SELECT seq, record_id, firewall_id, kind, observed_at, body FROM records WHERE batch_id = ? ORDER BY seq`, id)
	if err != nil {
		return nil, err
	}
	defer recRows.Close()
	for recRows.Next() {
		var r Record
		var obs string
		var gz []byte
		if err := recRows.Scan(&r.Seq, &r.RecordID, &r.FirewallID, &r.Kind, &obs, &gz); err != nil {
			return nil, err
		}
		r.ObservedAt, _ = time.Parse(TimeFormat, obs)
		if r.Body, err = decompress(gz); err != nil {
			return nil, err
		}
		b.Records = append(b.Records, r)
	}
	if len(b.Records) == 0 {
		// Records were pruned meanwhile: drop the empty batch.
		_, _ = s.db.ExecContext(ctx, `DELETE FROM batches WHERE batch_id = ?`, id)
		return s.NextBatch(ctx, newID, maxRecords, exclude)
	}
	return b, recRows.Err()
}

// Ack deletes an acknowledged batch and its records (only after the server confirmed
// durable storage).
func (s *Store) Ack(ctx context.Context, batchID string) error {
	tx, err := s.db.BeginTx(ctx, nil)
	if err != nil {
		return err
	}
	defer tx.Rollback()
	if _, err := tx.ExecContext(ctx, `DELETE FROM records WHERE batch_id = ?`, batchID); err != nil {
		return err
	}
	if _, err := tx.ExecContext(ctx, `DELETE FROM batches WHERE batch_id = ?`, batchID); err != nil {
		return err
	}
	if err := s.putTx(ctx, tx, "last_sync_at", []byte(s.now().Format(TimeFormat))); err != nil {
		return err
	}
	return tx.Commit()
}

// Fail records a failed attempt with the next retry time.
func (s *Store) Fail(ctx context.Context, batchID string, msg string, next time.Time) error {
	if len(msg) > 500 {
		msg = msg[:500]
	}
	_, err := s.db.ExecContext(ctx, `UPDATE batches SET attempts = attempts + 1, last_error = ?, next_attempt = ? WHERE batch_id = ?`, msg, next.UTC().Format(TimeFormat), batchID)
	return err
}

func (s *Store) putTx(ctx context.Context, tx *sql.Tx, key string, value []byte) error {
	_, err := tx.ExecContext(ctx, `INSERT INTO kv(key, value, updated_at) VALUES (?, ?, ?)
		ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at`, key, value, s.now().Format(TimeFormat))
	return err
}

// Stats describes the buffer for heartbeats.
type Stats struct {
	PendingRecords int64
	BufferBytes    int64
	OldestPending  *time.Time
	LastSyncAt     *time.Time
	DBBytes        int64
}

// Stats collects queue statistics.
func (s *Store) Stats(ctx context.Context) (Stats, error) {
	var st Stats
	var oldest sql.NullString
	if err := s.db.QueryRowContext(ctx, `SELECT COUNT(*), COALESCE(SUM(size), 0), MIN(observed_at) FROM records`).Scan(&st.PendingRecords, &st.BufferBytes, &oldest); err != nil {
		return st, err
	}
	if oldest.Valid {
		if t, err := time.Parse(TimeFormat, oldest.String); err == nil {
			st.OldestPending = &t
		}
	}
	if v, _ := s.Get(ctx, "last_sync_at"); v != nil {
		if t, err := time.Parse(TimeFormat, string(v)); err == nil {
			st.LastSyncAt = &t
		}
	}
	var pages, size int64
	_ = s.db.QueryRowContext(ctx, `PRAGMA page_count`).Scan(&pages)
	_ = s.db.QueryRowContext(ctx, `PRAGMA page_size`).Scan(&size)
	st.DBBytes = pages * size
	return st, nil
}

// EnforceLimits drops the oldest unacknowledged records when the buffer exceeds maxBytes or
// holds records older than maxAge. Every drop is recorded as a gap (never silently).
func (s *Store) EnforceLimits(ctx context.Context, maxBytes int64, maxAge time.Duration, reason string) (int64, error) {
	var dropped int64
	cutoff := s.now().Add(-maxAge).Format(TimeFormat)
	if maxAge > 0 {
		n, err := s.dropWhere(ctx, `observed_at < ?`, []any{cutoff}, "max_age")
		if err != nil {
			return dropped, err
		}
		dropped += n
	}
	for maxBytes > 0 {
		var total int64
		if err := s.db.QueryRowContext(ctx, `SELECT COALESCE(SUM(size), 0) FROM records`).Scan(&total); err != nil {
			return dropped, err
		}
		if total <= maxBytes {
			break
		}
		// Drop the oldest 5 % (at least 100 records) per round.
		var count int64
		_ = s.db.QueryRowContext(ctx, `SELECT COUNT(*) FROM records`).Scan(&count)
		limit := count / 20
		if limit < 100 {
			limit = 100
		}
		n, err := s.dropWhere(ctx, `seq IN (SELECT seq FROM records ORDER BY seq LIMIT ?)`, []any{limit}, reason)
		if err != nil {
			return dropped, err
		}
		if n == 0 {
			break
		}
		dropped += n
	}
	return dropped, nil
}

func (s *Store) dropWhere(ctx context.Context, where string, args []any, reason string) (int64, error) {
	tx, err := s.db.BeginTx(ctx, nil)
	if err != nil {
		return 0, err
	}
	defer tx.Rollback()
	rows, err := tx.QueryContext(ctx, `SELECT firewall_id, kind, MIN(observed_at), MAX(observed_at), COUNT(*) FROM records WHERE `+where+` GROUP BY firewall_id, kind`, args...)
	if err != nil {
		return 0, err
	}
	type gap struct {
		fw       int64
		kind     string
		from, to string
		n        int64
	}
	var gaps []gap
	for rows.Next() {
		var g gap
		if err := rows.Scan(&g.fw, &g.kind, &g.from, &g.to, &g.n); err != nil {
			rows.Close()
			return 0, err
		}
		gaps = append(gaps, g)
	}
	rows.Close()
	var total int64
	for _, g := range gaps {
		total += g.n
		if _, err := tx.ExecContext(ctx, `INSERT INTO gaps(firewall_id, data_type, from_ts, to_ts, reason) VALUES (?, ?, ?, ?, ?)`, g.fw, g.kind, g.from, g.to, reason); err != nil {
			return 0, err
		}
	}
	if total == 0 {
		return 0, nil
	}
	if _, err := tx.ExecContext(ctx, `DELETE FROM records WHERE `+where, args...); err != nil {
		return 0, err
	}
	if _, err := tx.ExecContext(ctx, `DELETE FROM batches WHERE batch_id NOT IN (SELECT DISTINCT batch_id FROM records WHERE batch_id IS NOT NULL)`); err != nil {
		return 0, err
	}
	return total, tx.Commit()
}

// Gap is an explicit data loss to report.
type Gap struct {
	ID         int64
	FirewallID *int64
	DataType   string
	From, To   string
	Reason     string
}

// UnreportedGaps lists gaps not yet acknowledged by a heartbeat.
func (s *Store) UnreportedGaps(ctx context.Context, limit int) ([]Gap, error) {
	rows, err := s.db.QueryContext(ctx, `SELECT id, firewall_id, data_type, from_ts, COALESCE(to_ts, ''), reason FROM gaps WHERE reported_at IS NULL ORDER BY id LIMIT ?`, limit)
	if err != nil {
		return nil, err
	}
	defer rows.Close()
	var out []Gap
	for rows.Next() {
		var g Gap
		var fw sql.NullInt64
		if err := rows.Scan(&g.ID, &fw, &g.DataType, &g.From, &g.To, &g.Reason); err != nil {
			return nil, err
		}
		if fw.Valid {
			v := fw.Int64
			g.FirewallID = &v
		}
		out = append(out, g)
	}
	return out, rows.Err()
}

// MarkGapsReported marks gaps as delivered.
func (s *Store) MarkGapsReported(ctx context.Context, ids []int64) error {
	for _, id := range ids {
		if _, err := s.db.ExecContext(ctx, `UPDATE gaps SET reported_at = ? WHERE id = ?`, s.now().Format(TimeFormat), id); err != nil {
			return err
		}
	}
	return nil
}

// AddGap records an explicit gap (e.g. log rotation detected locally).
func (s *Store) AddGap(ctx context.Context, firewallID int64, dataType, from, to, reason string) error {
	_, err := s.db.ExecContext(ctx, `INSERT INTO gaps(firewall_id, data_type, from_ts, to_ts, reason) VALUES (?, ?, ?, NULLIF(?, ''), ?)`, firewallID, dataType, from, to, reason)
	return err
}

// ---------------------------------------------------------------- log state

// Watermark returns the stored watermark of a log stream ("" if none).
func (s *Store) Watermark(ctx context.Context, firewallID int64, stream string) (string, error) {
	var w sql.NullString
	err := s.db.QueryRowContext(ctx, `SELECT watermark_local FROM log_state WHERE firewall_id = ? AND stream = ?`, firewallID, stream).Scan(&w)
	if errors.Is(err, sql.ErrNoRows) {
		return "", nil
	}
	return w.String, err
}

// CommitLogWindow queues the log record, remembers the fingerprints and advances the watermark
// in ONE transaction: progress is only confirmed together with durable storage.
func (s *Store) CommitLogWindow(ctx context.Context, rec *Record, firewallID int64, stream, newWatermark string, fingerprints map[string]string) error {
	tx, err := s.db.BeginTx(ctx, nil)
	if err != nil {
		return err
	}
	defer tx.Rollback()
	now := s.now().Format(TimeFormat)
	if rec != nil {
		gz, err := compress(rec.Body)
		if err != nil {
			return err
		}
		if _, err := tx.ExecContext(ctx, `INSERT OR IGNORE INTO records(record_id, firewall_id, kind, observed_at, body, size, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)`,
			rec.RecordID, rec.FirewallID, rec.Kind, rec.ObservedAt.UTC().Format(TimeFormat), gz, len(gz), now); err != nil {
			return err
		}
	}
	for fp, ts := range fingerprints {
		if _, err := tx.ExecContext(ctx, `INSERT OR IGNORE INTO sent_fingerprints(firewall_id, fingerprint, local_ts) VALUES (?, ?, ?)`, firewallID, fp, ts); err != nil {
			return err
		}
	}
	if newWatermark != "" {
		if _, err := tx.ExecContext(ctx, `INSERT INTO log_state(firewall_id, stream, watermark_local, updated_at) VALUES (?, ?, ?, ?)
			ON CONFLICT(firewall_id, stream) DO UPDATE SET watermark_local = MAX(COALESCE(log_state.watermark_local, ''), excluded.watermark_local), updated_at = excluded.updated_at`,
			firewallID, stream, newWatermark, now); err != nil {
			return err
		}
	}
	return tx.Commit()
}

// KnownFingerprints returns which of the given fingerprints were already queued.
func (s *Store) KnownFingerprints(ctx context.Context, firewallID int64, fps []string) (map[string]bool, error) {
	known := map[string]bool{}
	for i := 0; i < len(fps); i += 400 {
		end := i + 400
		if end > len(fps) {
			end = len(fps)
		}
		chunk := fps[i:end]
		args := []any{firewallID}
		ph := make([]string, len(chunk))
		for j, fp := range chunk {
			ph[j] = "?"
			args = append(args, fp)
		}
		rows, err := s.db.QueryContext(ctx, `SELECT fingerprint FROM sent_fingerprints WHERE firewall_id = ? AND fingerprint IN (`+strings.Join(ph, ",")+`)`, args...)
		if err != nil {
			return nil, err
		}
		for rows.Next() {
			var fp string
			if err := rows.Scan(&fp); err != nil {
				rows.Close()
				return nil, err
			}
			known[fp] = true
		}
		rows.Close()
	}
	return known, nil
}

// PruneFingerprints removes fingerprints older than the given local timestamp.
func (s *Store) PruneFingerprints(ctx context.Context, firewallID int64, before string) error {
	_, err := s.db.ExecContext(ctx, `DELETE FROM sent_fingerprints WHERE firewall_id = ? AND local_ts < ?`, firewallID, before)
	return err
}

// ---------------------------------------------------------------- poll state

// PollState returns the last payload hash and last full delivery time.
func (s *Store) PollState(ctx context.Context, firewallID int64, endpoint string) (string, time.Time, error) {
	var hash, full sql.NullString
	err := s.db.QueryRowContext(ctx, `SELECT last_hash, last_full_at FROM poll_state WHERE firewall_id = ? AND endpoint = ?`, firewallID, endpoint).Scan(&hash, &full)
	if errors.Is(err, sql.ErrNoRows) {
		return "", time.Time{}, nil
	}
	t, _ := time.Parse(TimeFormat, full.String)
	return hash.String, t, err
}

// EnqueueWithPollState queues a record and stores the poll state atomically.
func (s *Store) EnqueueWithPollState(ctx context.Context, rec Record, endpoint, hash string, full bool) error {
	tx, err := s.db.BeginTx(ctx, nil)
	if err != nil {
		return err
	}
	defer tx.Rollback()
	gz, err := compress(rec.Body)
	if err != nil {
		return err
	}
	now := s.now().Format(TimeFormat)
	if _, err := tx.ExecContext(ctx, `INSERT OR IGNORE INTO records(record_id, firewall_id, kind, observed_at, body, size, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)`,
		rec.RecordID, rec.FirewallID, rec.Kind, rec.ObservedAt.UTC().Format(TimeFormat), gz, len(gz), now); err != nil {
		return err
	}
	if full {
		_, err = tx.ExecContext(ctx, `INSERT INTO poll_state(firewall_id, endpoint, last_hash, last_full_at) VALUES (?, ?, ?, ?)
			ON CONFLICT(firewall_id, endpoint) DO UPDATE SET last_hash = excluded.last_hash, last_full_at = excluded.last_full_at`, rec.FirewallID, endpoint, hash, now)
	} else {
		_, err = tx.ExecContext(ctx, `INSERT INTO poll_state(firewall_id, endpoint, last_hash) VALUES (?, ?, ?)
			ON CONFLICT(firewall_id, endpoint) DO UPDATE SET last_hash = excluded.last_hash`, rec.FirewallID, endpoint, hash)
	}
	if err != nil {
		return err
	}
	return tx.Commit()
}

// ---------------------------------------------------------------- re-imports

// MarkReimportDone records a completed manual re-import.
func (s *Store) MarkReimportDone(ctx context.Context, id string, firewallID int64) error {
	_, err := s.db.ExecContext(ctx, `INSERT OR IGNORE INTO reimports(id, firewall_id, done_at) VALUES (?, ?, ?)`, id, firewallID, s.now().Format(TimeFormat))
	return err
}

// ReimportDone reports whether a re-import id was already executed.
func (s *Store) ReimportDone(ctx context.Context, id string) (bool, error) {
	var n int
	err := s.db.QueryRowContext(ctx, `SELECT COUNT(*) FROM reimports WHERE id = ?`, id).Scan(&n)
	return n > 0, err
}

// UnreportedReimports returns completed re-imports not yet reported.
func (s *Store) UnreportedReimports(ctx context.Context) (map[string]int64, error) {
	rows, err := s.db.QueryContext(ctx, `SELECT id, firewall_id FROM reimports WHERE reported_at IS NULL`)
	if err != nil {
		return nil, err
	}
	defer rows.Close()
	out := map[string]int64{}
	for rows.Next() {
		var id string
		var fw int64
		if err := rows.Scan(&id, &fw); err != nil {
			return nil, err
		}
		out[id] = fw
	}
	return out, rows.Err()
}

// MarkReimportsReported marks re-imports as reported.
func (s *Store) MarkReimportsReported(ctx context.Context, ids []string) error {
	for _, id := range ids {
		if _, err := s.db.ExecContext(ctx, `UPDATE reimports SET reported_at = ? WHERE id = ?`, s.now().Format(TimeFormat), id); err != nil {
			return err
		}
	}
	return nil
}

// ---------------------------------------------------------------- maintenance

// Backup writes a consistent copy of the database (safe with WAL while running).
func (s *Store) Backup(ctx context.Context, target string) error {
	if strings.ContainsAny(target, "'\x00") {
		return errors.New("invalid backup path")
	}
	_, err := s.db.ExecContext(ctx, `VACUUM INTO '`+target+`'`)
	return err
}

// Checkpoint truncates the WAL (periodic housekeeping).
func (s *Store) Checkpoint(ctx context.Context) error {
	_, err := s.db.ExecContext(ctx, `PRAGMA wal_checkpoint(TRUNCATE)`)
	return err
}

// Healthy runs a quick integrity probe.
func (s *Store) Healthy(ctx context.Context) error {
	var r string
	if err := s.db.QueryRowContext(ctx, `PRAGMA quick_check(1)`).Scan(&r); err != nil {
		return err
	}
	if r != "ok" {
		return fmt.Errorf("quick_check: %s", r)
	}
	return nil
}

func compress(b []byte) ([]byte, error) {
	var buf bytes.Buffer
	zw := gzip.NewWriter(&buf)
	if _, err := zw.Write(b); err != nil {
		return nil, err
	}
	if err := zw.Close(); err != nil {
		return nil, err
	}
	return buf.Bytes(), nil
}

func decompress(b []byte) ([]byte, error) {
	zr, err := gzip.NewReader(bytes.NewReader(b))
	if err != nil {
		return nil, err
	}
	defer zr.Close()
	return io.ReadAll(zr)
}

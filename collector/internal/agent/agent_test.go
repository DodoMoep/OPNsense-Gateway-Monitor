package agent

import (
	"bytes"
	"compress/gzip"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/config"
	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/opnsense"
	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/secrets"
	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/server"
	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/store"
)

func fixture(t *testing.T, rel string) []byte {
	t.Helper()
	b, err := os.ReadFile(filepath.Join("..", "..", "..", "test-fixtures", "opnsense", rel))
	if err != nil {
		t.Fatal(err)
	}
	return b
}

// mockOPNsense serves the real anonymized 26.7 fixtures.
func mockOPNsense(t *testing.T, down *atomic.Bool) *httptest.Server {
	files := map[string]string{
		"/api/routes/gateway/status":            "real-26.7/logs-and-status/GatewayStatus.json",
		"/api/diagnostics/interface/get_routes": "real-26.7/logs-and-status/RoutingTable.json",
		"/api/routing/settings/search_gateway":  "real-26.7/configuration/GatewaySearch.json",
		"/api/routing/settings/get":             "real-26.7/configuration/RoutingSettings.json",
		"/api/routing/group_settings/search":    "real-26.7/configuration/GatewayGroupSearch.json",
	}
	return httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if down.Load() {
			w.WriteHeader(http.StatusBadGateway)
			return
		}
		if u, p, _ := r.BasicAuth(); u != "fw-key" || p != "fw-secret" {
			w.WriteHeader(http.StatusUnauthorized)
			return
		}
		if f, ok := files[r.URL.Path]; ok {
			_, _ = w.Write(fixture(t, f))
			return
		}
		var q struct {
			SearchPhrase string `json:"searchPhrase"`
			Current      int    `json:"current"`
		}
		_ = json.NewDecoder(r.Body).Decode(&q)
		file := map[string]string{
			"ALERT":    "real-26.7/logs-and-status/gateways_filter_1.json",
			"MONITOR":  "real-26.7/logs-and-status/gateways_filter_2.json",
			"ROUTING:": "real-26.7/logs-and-status/system_filter_1.json",
		}[q.SearchPhrase]
		if file == "" || q.Current > 1 {
			_, _ = w.Write([]byte(`{"rows":[],"total_rows":0}`))
			return
		}
		_, _ = w.Write(fixture(t, file))
	}))
}

// mockServer implements protocol v1 with failure switches.
type mockServer struct {
	mu          sync.Mutex
	down        atomic.Bool
	dropNextAck atomic.Bool
	rotate      atomic.Bool
	records     map[string]json.RawMessage
	batchSeen   map[string]int
	heartbeats  []map[string]any
	token       string
	fwURL       string
}

func (m *mockServer) setToken(v string) {
	m.mu.Lock()
	m.token = v
	m.mu.Unlock()
}

func (m *mockServer) getToken() string {
	m.mu.Lock()
	defer m.mu.Unlock()
	return m.token
}

func (m *mockServer) handler(t *testing.T) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if m.down.Load() {
			w.WriteHeader(http.StatusServiceUnavailable)
			return
		}
		writeJSON := func(v any) {
			w.Header().Set("Content-Type", "application/json")
			_ = json.NewEncoder(w).Encode(v)
		}
		if r.URL.Path == "/api/v1/collector/register" {
			var req server.RegisterRequest
			_ = json.NewDecoder(r.Body).Decode(&req)
			if req.RegistrationToken != "ogmc_reg_ok" {
				w.WriteHeader(401)
				return
			}
			m.setToken("ogmc_acc_1")
			writeJSON(map[string]any{"collector_uuid": "c-uuid", "access_token": "ogmc_acc_1", "heartbeat_interval": 30, "server_time": time.Now().UTC().Format(time.RFC3339)})
			return
		}
		if r.Header.Get("Authorization") != "Bearer "+m.getToken() {
			w.WriteHeader(401)
			return
		}
		switch r.URL.Path {
		case "/api/v1/collector/configuration":
			writeJSON(map[string]any{
				"version": 1, "protocol_version": 1, "heartbeat_interval": 30, "config_check_interval": 60,
				"buffer": map[string]any{"max_days": 30, "max_mb": 100}, "sync": map[string]any{"batch_size": 50, "parallelism": 1},
				"logs": map[string]any{"page_size": 100, "overlap_seconds": 4500, "max_pages_incremental": 2, "max_pages_initial": 2, "initial_lookback_days": 3650,
					"streams": []map[string]any{{"log_type": "gateways", "search_phrase": "ALERT"}, {"log_type": "system", "search_phrase": "ROUTING:"}}},
				"firewalls": []map[string]any{{"id": 12, "name": "fw", "base_url": m.fwURL, "api_key": "fw-key", "api_secret": "fw-secret",
					"verify_tls": true, "timeout_seconds": 2, "timezone": "Europe/Berlin", "intervals": map[string]int{}}},
			})
		case "/api/v1/collector/heartbeat":
			var hb map[string]any
			_ = json.NewDecoder(r.Body).Decode(&hb)
			m.mu.Lock()
			m.heartbeats = append(m.heartbeats, hb)
			m.mu.Unlock()
			writeJSON(map[string]any{"server_time": time.Now().UTC().Format(time.RFC3339), "config_version": 1, "rotate_credentials": m.rotate.Load()})
		case "/api/v1/collector/credentials/rotate":
			m.rotate.Store(false)
			m.setToken("ogmc_acc_2")
			writeJSON(map[string]any{"access_token": "ogmc_acc_2"})
		case "/api/v1/collector/batches":
			var body io.Reader = r.Body
			if r.Header.Get("Content-Encoding") == "gzip" {
				zr, err := gzip.NewReader(r.Body)
				if err != nil {
					w.WriteHeader(400)
					return
				}
				body = zr
			}
			var req server.BatchRequest
			if err := json.NewDecoder(body).Decode(&req); err != nil {
				w.WriteHeader(400)
				return
			}
			m.mu.Lock()
			m.batchSeen[req.BatchID]++
			accepted, dup := 0, 0
			for _, raw := range req.Records {
				var env struct {
					RecordID string `json:"record_id"`
				}
				_ = json.Unmarshal(raw, &env)
				if _, ok := m.records[env.RecordID]; ok {
					dup++
					continue
				}
				m.records[env.RecordID] = raw
				accepted++
			}
			m.mu.Unlock()
			if m.dropNextAck.Swap(false) {
				// Stored durably, but the acknowledgement never reaches the collector.
				hj, _ := w.(http.Hijacker)
				conn, _, _ := hj.Hijack()
				conn.Close()
				return
			}
			writeJSON(map[string]any{"batch_id": req.BatchID, "status": "processed", "accepted": accepted, "duplicates": dup, "rejected": 0})
		default:
			w.WriteHeader(404)
		}
	})
}

type env struct {
	dir     string
	opnDown *atomic.Bool
	opn     *httptest.Server
	mock    *mockServer
	srv     *httptest.Server
	key     []byte
}

func newEnv(t *testing.T) *env {
	e := &env{dir: t.TempDir(), opnDown: &atomic.Bool{}, key: bytes.Repeat([]byte{7}, 32)}
	e.opn = mockOPNsense(t, e.opnDown)
	e.mock = &mockServer{records: map[string]json.RawMessage{}, batchSeen: map[string]int{}, fwURL: e.opn.URL}
	e.srv = httptest.NewServer(e.mock.handler(t))
	t.Cleanup(func() { e.srv.Close(); e.opn.Close() })
	return e
}

func (e *env) agent(t *testing.T) (*Agent, *store.Store) {
	ctx := context.Background()
	st, err := store.Open(ctx, filepath.Join(e.dir, "collector.db"))
	if err != nil {
		t.Fatal(err)
	}
	box, _ := secrets.NewBox(e.key)
	srv, _ := server.NewClient(e.srv.URL, "", 5*time.Second, false, "test")
	rt := config.Runtime{ServerURL: e.srv.URL, RegistrationToken: "ogmc_reg_ok", DataDir: e.dir, HTTPTimeout: 5 * time.Second}
	a := New(rt, st, box, srv, slog.New(slog.NewTextHandler(io.Discard, nil)), "test")
	if err := a.loadState(ctx); err != nil {
		t.Fatal(err)
	}
	return a, st
}

func (e *env) pollAll(t *testing.T, a *Agent) (ok int) {
	c := a.Central()
	fw := c.Firewalls[0]
	client, err := opnsense.NewClient(opnsense.Target{BaseURL: fw.BaseURL, APIKey: fw.APIKey, APISecret: fw.APISecret, VerifyTLS: true, Timeout: 2 * time.Second})
	if err != nil {
		t.Fatal(err)
	}
	for _, ep := range opnsense.Endpoints {
		if a.PollOnce(context.Background(), client, fw, ep, *c) {
			ok++
		}
	}
	return ok
}

func TestOfflineBufferRestartAndLostAck(t *testing.T) {
	ctx := context.Background()
	e := newEnv(t)
	a, st := e.agent(t)

	// Registration and configuration (stored encrypted).
	a.registrationLoop(ctx)
	if a.Identity() == nil || a.Identity().AccessToken != "ogmc_acc_1" {
		t.Fatal("registration failed")
	}
	if err := a.refreshConfig(ctx); err != nil {
		t.Fatal(err)
	}
	rawIdentity, _ := st.Get(ctx, keyIdentity)
	rawConfig, _ := st.Get(ctx, keyConfig)
	if bytes.Contains(rawIdentity, []byte("ogmc_acc_1")) || bytes.Contains(rawConfig, []byte("fw-secret")) {
		t.Fatal("secrets stored in plaintext")
	}

	// Scenario E: central server down -> local collection continues.
	e.mock.down.Store(true)
	if ok := e.pollAll(t, a); ok != len(opnsense.Endpoints) {
		t.Fatalf("polls ok=%d", ok)
	}
	if _, err := a.SyncOnce(ctx, &sync.Map{}); err == nil {
		t.Fatal("sync must fail while server is down")
	}
	stats, _ := st.Stats(ctx)
	queued := stats.PendingRecords
	if queued < 7 {
		t.Fatalf("expected buffered records, got %d", queued)
	}

	// Scenario F: restart while offline; identity, configuration and queue survive.
	st.Close()
	a, st = e.agent(t)
	defer st.Close()
	if a.Identity() == nil || a.Central() == nil || len(a.Central().Firewalls) != 1 {
		t.Fatal("state lost after restart")
	}
	if s2, _ := st.Stats(ctx); s2.PendingRecords != queued {
		t.Fatalf("queue lost: %d != %d", s2.PendingRecords, queued)
	}
	// A second round of logs after restart re-uses watermarks/fingerprints: no new log rows.
	before, _ := st.Stats(ctx)
	fw := a.Central().Firewalls[0]
	client, _ := opnsense.NewClient(opnsense.Target{BaseURL: fw.BaseURL, APIKey: fw.APIKey, APISecret: fw.APISecret, VerifyTLS: true, Timeout: 2 * time.Second})
	a.PollOnce(ctx, client, fw, opnsense.GatewayLog, *a.Central())
	after, _ := st.Stats(ctx)
	if after.PendingRecords != before.PendingRecords {
		t.Fatalf("overlapping log window queued duplicates: %d -> %d", before.PendingRecords, after.PendingRecords)
	}

	// Scenario I: server back, batch stored but acknowledgement lost.
	e.mock.down.Store(false)
	e.mock.dropNextAck.Store(true)
	st.SetClock(func() time.Time { return time.Now().UTC().Add(time.Hour) }) // failed batches are due
	if _, err := a.SyncOnce(ctx, &sync.Map{}); err == nil {
		t.Fatal("lost ack must be treated as failure")
	}
	for i := 0; i < 20; i++ {
		sent, err := a.SyncOnce(ctx, &sync.Map{})
		if err != nil {
			t.Fatal(err)
		}
		if !sent {
			break
		}
	}
	if s, _ := st.Stats(ctx); s.PendingRecords != 0 {
		t.Fatalf("records left: %d", s.PendingRecords)
	}
	e.mock.mu.Lock()
	defer e.mock.mu.Unlock()
	if int64(len(e.mock.records)) != queued {
		t.Fatalf("server has %d unique records, expected %d", len(e.mock.records), queued)
	}
	resent := false
	for _, n := range e.mock.batchSeen {
		if n == 2 {
			resent = true
		}
	}
	if !resent {
		t.Fatal("lost batch was not re-sent with the same batch id")
	}
	// Original observation times are preserved in the envelopes.
	for _, raw := range e.mock.records {
		var env struct {
			ObservedAt string `json:"observed_at"`
			FirewallID int64  `json:"firewall_id"`
		}
		_ = json.Unmarshal(raw, &env)
		if env.FirewallID != 12 || !strings.HasSuffix(env.ObservedAt, "Z") {
			t.Fatalf("bad envelope %s", raw)
		}
	}
}

func TestFirewallDownQueuesPollErrorsNotData(t *testing.T) {
	ctx := context.Background()
	e := newEnv(t)
	a, st := e.agent(t)
	defer st.Close()
	a.registrationLoop(ctx)
	_ = a.refreshConfig(ctx)
	e.opnDown.Store(true)
	if ok := e.pollAll(t, a); ok != 0 {
		t.Fatalf("polls should fail, ok=%d", ok)
	}
	b, _ := st.NextBatch(ctx, newUUID, 100, nil)
	for _, r := range b.Records {
		if r.Kind != "poll_error" {
			t.Fatalf("unexpected record kind %s", r.Kind)
		}
		if !bytes.Contains(r.Body, []byte(`"error_class":"server_error"`)) {
			t.Fatalf("missing error class: %s", r.Body)
		}
	}
}

func TestHeartbeatRotationAndGapReporting(t *testing.T) {
	ctx := context.Background()
	e := newEnv(t)
	a, st := e.agent(t)
	defer st.Close()
	a.registrationLoop(ctx)
	_ = a.refreshConfig(ctx)
	_ = st.AddGap(ctx, 12, "gateway_status", "2026-12-09T08:00:00Z", "2026-12-09T08:10:00Z", "buffer_limit")
	e.mock.rotate.Store(true)

	if err := a.HeartbeatOnce(ctx); err != nil {
		t.Fatal(err)
	}
	if a.Identity().AccessToken != "ogmc_acc_2" {
		t.Fatal("credentials not rotated")
	}
	if err := a.HeartbeatOnce(ctx); err != nil {
		t.Fatalf("heartbeat with rotated token: %v", err)
	}
	e.mock.mu.Lock()
	first := e.mock.heartbeats[0]
	second := e.mock.heartbeats[1]
	e.mock.mu.Unlock()
	gaps, _ := first["data_gaps"].([]any)
	if len(gaps) != 1 || first["protocol_version"].(float64) != 1 || first["timestamp"] == "" {
		t.Fatalf("heartbeat payload %v", first)
	}
	if second["data_gaps"] != nil {
		t.Fatal("gap reported twice")
	}
}

func TestHousekeepingWritesHealthFile(t *testing.T) {
	e := newEnv(t)
	a, st := e.agent(t)
	defer st.Close()
	a.HousekeepingOnce(context.Background(), true)
	status, ok := CheckHealthFile(filepath.Join(e.dir, "health.json"), time.Minute)
	if !ok {
		t.Fatalf("health %s", status)
	}
}

func TestBackoffBounds(t *testing.T) {
	for i := 1; i < 30; i++ {
		d := Backoff(i, time.Second, time.Minute)
		if d < 500*time.Millisecond || d > time.Minute {
			t.Fatalf("attempt %d: %s", i, d)
		}
	}
	if fmt.Sprint(newUUID())[14] != '4' {
		t.Fatal("not a v4 uuid")
	}
}

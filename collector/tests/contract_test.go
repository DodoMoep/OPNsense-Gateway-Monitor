// Package tests contains cross-component contract tests between the collector and the server.
package tests

import (
	"compress/gzip"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"testing"
	"time"

	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/server"
)

// TestBatchRequestMatchesServerContract verifies the wire format expected by
// server/app/Http/Controllers/Api/V1/CollectorProtocolController::storeBatch.
func TestBatchRequestMatchesServerContract(t *testing.T) {
	var got map[string]any
	var encoding, auth, contentType string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		encoding, auth, contentType = r.Header.Get("Content-Encoding"), r.Header.Get("Authorization"), r.Header.Get("Content-Type")
		zr, err := gzip.NewReader(r.Body)
		if err != nil {
			w.WriteHeader(400)
			return
		}
		raw, _ := io.ReadAll(zr)
		_ = json.Unmarshal(raw, &got)
		_ = json.NewEncoder(w).Encode(map[string]any{"batch_id": got["batch_id"], "status": "processed", "accepted": 1})
	}))
	defer srv.Close()

	c, err := server.NewClient(srv.URL, "", 5*time.Second, false, "test")
	if err != nil {
		t.Fatal(err)
	}
	c.SetToken("ogmc_acc_x")
	record := json.RawMessage(`{"record_id":"0b8e7f1c-2f53-4a7c-8f7e-3b1f9a0c1d2e","firewall_id":12,"kind":"gateway_status","endpoint":"gateway_status","observed_at":"2026-12-09T08:00:00Z","http_status":200,"duration_ms":41,"payload":{"items":[]}}`)
	resp, err := c.SendBatch(t.Context(), server.BatchRequest{BatchID: "6f1c4c1e-8a7b-4b8f-9a0c-1d2e3f4a5b6c", Records: []json.RawMessage{record}})
	if err != nil {
		t.Fatal(err)
	}
	if resp.Accepted != 1 || encoding != "gzip" || auth != "Bearer ogmc_acc_x" || contentType != "application/json" {
		t.Fatalf("unexpected request: enc=%q auth=%q ct=%q resp=%+v", encoding, auth, contentType, resp)
	}
	records, _ := got["records"].([]any)
	if got["batch_id"] != "6f1c4c1e-8a7b-4b8f-9a0c-1d2e3f4a5b6c" || len(records) != 1 {
		t.Fatalf("payload %v", got)
	}
	first := records[0].(map[string]any)
	for _, field := range []string{"record_id", "firewall_id", "kind", "observed_at"} {
		if _, ok := first[field]; !ok {
			t.Fatalf("record misses required field %s", field)
		}
	}
}

// TestUnconfirmedBatchIsAnError ensures a 200 without "processed" is never treated as ack.
func TestUnconfirmedBatchIsAnError(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		_, _ = w.Write([]byte(`{"batch_id":"x","status":"received"}`))
	}))
	defer srv.Close()
	c, _ := server.NewClient(srv.URL, "", 5*time.Second, false, "test")
	if _, err := c.SendBatch(t.Context(), server.BatchRequest{BatchID: "x"}); err == nil {
		t.Fatal("unconfirmed batch accepted as acknowledged")
	}
}

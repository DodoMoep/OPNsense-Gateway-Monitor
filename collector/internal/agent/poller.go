package agent

import (
	"context"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	mrand "math/rand/v2"
	"sort"
	"strings"
	"sync"
	"time"

	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/config"
	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/logs"
	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/opnsense"
	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/store"
)

var defaultIntervals = map[string]int{
	opnsense.GatewayStatus: 30, opnsense.Routes: 30, opnsense.GatewayLog: 60, opnsense.SystemLog: 60,
	opnsense.GatewayConfig: 900, opnsense.RoutingSettings: 900, opnsense.GroupConfig: 900,
}

// fullRoutesEvery forces a full routing table record even without changes.
const fullRoutesEvery = 15 * time.Minute

// pollerManager (re)starts one goroutine per firewall and endpoint whenever the configuration
// version changes. A single goroutine per endpoint guarantees no parallel polls of the same
// data type of the same firewall.
func (a *Agent) pollerManager(ctx context.Context) {
	var (
		cancel  context.CancelFunc
		wg      sync.WaitGroup
		version = -1
	)
	stop := func() {
		if cancel != nil {
			cancel()
			wg.Wait()
			cancel = nil
		}
	}
	defer stop()
	for {
		c := a.Central()
		if c != nil && c.Version != version {
			stop()
			version = c.Version
			var pctx context.Context
			pctx, cancel = context.WithCancel(ctx)
			for _, fw := range c.Firewalls {
				client, err := opnsense.NewClient(opnsense.Target{
					BaseURL: fw.BaseURL, APIKey: fw.APIKey, APISecret: fw.APISecret, VerifyTLS: fw.VerifyTLS,
					AllowInsecureTLS: fw.AllowInsecureTLS, CACertificate: fw.CACertificate,
					Timeout: time.Duration(max(fw.TimeoutSeconds, 2)) * time.Second,
				})
				if err != nil {
					a.log.Error("invalid firewall configuration", "firewall_id", fw.ID, "error", err.Error())
					continue
				}
				for _, endpoint := range opnsense.Endpoints {
					if !enabled(fw, endpoint) {
						continue
					}
					wg.Add(1)
					go func(fw config.Firewall, endpoint string) {
						defer wg.Done()
						a.pollLoop(pctx, client, fw, endpoint, *c)
					}(fw, endpoint)
				}
			}
			a.log.Info("pollers started", "config_version", version, "firewalls", len(c.Firewalls))
		}
		select {
		case <-ctx.Done():
			return
		case <-time.After(5 * time.Second):
		}
	}
}

func enabled(fw config.Firewall, endpoint string) bool {
	if len(fw.Functions) == 0 {
		return true
	}
	for _, f := range fw.Functions {
		if f == endpoint {
			return true
		}
	}
	return false
}

func (a *Agent) pollLoop(ctx context.Context, client *opnsense.Client, fw config.Firewall, endpoint string, c config.Central) {
	interval := fw.Interval(endpoint, defaultIntervals[endpoint])
	// Spread polls over the interval (stable per firewall/endpoint + random part).
	offset := time.Duration(mrand.Int64N(int64(interval)))
	if !sleepCtx(ctx, offset) {
		return
	}
	failures := 0
	for {
		ok := a.PollOnce(ctx, client, fw, endpoint, c)
		wait := interval
		if ok {
			failures = 0
		} else {
			failures++
			if b := Backoff(failures, 5*time.Second, 10*time.Minute); b > wait {
				wait = b
			}
		}
		if !sleepCtx(ctx, wait) {
			return
		}
	}
}

// PollOnce performs one poll of an endpoint and durably queues the outcome. It returns false
// on failure (the failure itself is also queued as poll_error observation).
func (a *Agent) PollOnce(ctx context.Context, client *opnsense.Client, fw config.Firewall, endpoint string, c config.Central) bool {
	if endpoint == opnsense.GatewayLog || endpoint == opnsense.SystemLog {
		return a.pollLogs(ctx, client, fw, endpoint, c)
	}
	res := client.Call(ctx, endpoint, nil)
	if ctx.Err() != nil {
		return true
	}
	if !res.OK() {
		a.queueError(ctx, fw.ID, endpoint, res.ObservedAt, res.HTTPStatus, res.DurationMs, res.ErrorClass, res.Error)
		return false
	}
	payload := json.RawMessage(res.Payload)
	full := true
	hash := ""
	if endpoint == opnsense.Routes {
		var compact map[string]any
		payload, compact, hash = routesPayload(res.Payload)
		prevHash, lastFull, _ := a.store.PollState(ctx, fw.ID, endpoint)
		if prevHash == hash && a.now().Sub(lastFull) < fullRoutesEvery && compact != nil {
			b, _ := json.Marshal(compact)
			payload = b
			full = false
		}
	}
	rec, err := envelope(fw.ID, endpoint, endpoint, res, payload)
	if err != nil {
		a.log.Error("record encoding failed", "error", err.Error())
		return false
	}
	if endpoint == opnsense.Routes {
		err = a.store.EnqueueWithPollState(ctx, rec, endpoint, hash, full)
	} else {
		err = a.store.Enqueue(ctx, []store.Record{rec})
	}
	if err != nil {
		a.log.Error("queueing record failed", "firewall_id", fw.ID, "endpoint", endpoint, "error", err.Error())
		a.health.Set("store", "write_failed")
		return false
	}
	a.signal(a.syncWake)
	return true
}

// routesPayload returns the full payload, the compact form (default routes only) and a hash
// over the full table.
func routesPayload(raw []byte) (json.RawMessage, map[string]any, string) {
	var rows []map[string]any
	if err := json.Unmarshal(raw, &rows); err != nil {
		var wrapped struct {
			Rows []map[string]any `json:"rows"`
		}
		if json.Unmarshal(raw, &wrapped) != nil {
			return raw, nil, hashOf(raw)
		}
		rows = wrapped.Rows
	}
	var defaults []map[string]any
	keys := make([]string, 0, len(rows))
	for _, r := range rows {
		keys = append(keys, fmt.Sprint(r["proto"], "|", r["destination"], "|", r["gateway"], "|", r["netif"], "|", r["flags"]))
		if r["destination"] == "default" {
			defaults = append(defaults, r)
		}
	}
	sort.Strings(keys)
	return raw, map[string]any{"default_routes": defaults, "route_count": len(rows)}, hashOf([]byte(strings.Join(keys, "\n")))
}

func hashOf(b []byte) string {
	s := sha256.Sum256(b)
	return hex.EncodeToString(s[:])
}

func (a *Agent) queueError(ctx context.Context, firewallID int64, endpoint string, at time.Time, status int, ms int64, class, msg string) {
	env := map[string]any{
		"record_id": newUUID(), "firewall_id": firewallID, "kind": "poll_error", "endpoint": endpoint,
		"observed_at": at.UTC().Format(time.RFC3339), "duration_ms": ms, "error_class": class, "error": msg,
	}
	if status > 0 {
		env["http_status"] = status
	}
	body, _ := json.Marshal(env)
	if err := a.store.Enqueue(ctx, []store.Record{{RecordID: env["record_id"].(string), FirewallID: firewallID, Kind: "poll_error", ObservedAt: at, Body: body}}); err != nil {
		a.log.Error("queueing poll error failed", "error", err.Error())
	}
	a.log.Warn("poll failed", "firewall_id", firewallID, "endpoint", endpoint, "error_class", class)
}

func envelope(firewallID int64, kind, endpoint string, res opnsense.Result, payload json.RawMessage) (store.Record, error) {
	id := newUUID()
	env := map[string]any{
		"record_id": id, "firewall_id": firewallID, "kind": kind, "endpoint": endpoint,
		"observed_at": res.ObservedAt.UTC().Format(time.RFC3339), "http_status": res.HTTPStatus,
		"duration_ms": res.DurationMs, "payload": payload,
	}
	body, err := json.Marshal(env)
	return store.Record{RecordID: id, FirewallID: firewallID, Kind: kind, ObservedAt: res.ObservedAt, Body: body}, err
}

// pollLogs imports all streams of one log type (incremental, or a requested re-import).
func (a *Agent) pollLogs(ctx context.Context, client *opnsense.Client, fw config.Firewall, endpoint string, c config.Central) bool {
	logType := "gateways"
	if endpoint == opnsense.SystemLog {
		logType = "system"
	}
	ok := true
	for _, stream := range c.Logs.Streams {
		if stream.LogType != logType {
			continue
		}
		if !a.importStream(ctx, client, fw, endpoint, stream, c.Logs, "") {
			ok = false
		}
	}
	// Manual re-import requested via the server UI.
	if ok && fw.Reimport != nil && fw.Reimport.ID != "" {
		if done, _ := a.store.ReimportDone(ctx, fw.Reimport.ID+":"+logType); !done {
			all := true
			for _, stream := range c.Logs.Streams {
				if stream.LogType == logType && !a.importStream(ctx, client, fw, endpoint, stream, c.Logs, fw.Reimport.FromLocal) {
					all = false
				}
			}
			if all {
				_ = a.store.MarkReimportDone(ctx, fw.Reimport.ID+":"+logType, fw.ID)
			}
		}
	}
	return ok
}

// importStream runs one paginated import and commits rows, fingerprints and watermark atomically.
func (a *Agent) importStream(ctx context.Context, client *opnsense.Client, fw config.Firewall, endpoint string, stream config.Stream, lc config.Logs, reimportFrom string) bool {
	key := "log:" + stream.LogType + ":" + stream.SearchPhrase
	watermark, err := a.store.Watermark(ctx, fw.ID, key)
	if err != nil {
		return false
	}
	loc := loadLocation(fw.Timezone)
	var cutoff string
	maxPages := lc.MaxPagesIncremental
	switch {
	case reimportFrom != "":
		cutoff, maxPages = logs.Normalize(reimportFrom), lc.MaxPagesInitial
	case watermark != "":
		cutoff = logs.SubtractSeconds(watermark, lc.OverlapSeconds)
	default:
		cutoff = a.now().In(loc).AddDate(0, 0, -lc.InitialLookbackDays).Format("2006-01-02T15:04:05")
		maxPages = lc.MaxPagesInitial
	}
	pageSize := lc.PageSize
	if pageSize > 1000 {
		pageSize = 1000
	}
	observedAt := a.now().Truncate(time.Second)
	start := time.Now()
	window := logs.Fetch(ctx, func(ctx context.Context, page int) opnsense.Result {
		return client.Logs(ctx, stream.LogType, page, pageSize, stream.SearchPhrase)
	}, pageSize, maxPages, cutoff)
	if ctx.Err() != nil {
		return true
	}
	if window.Failed() {
		a.queueError(ctx, fw.ID, endpoint, observedAt, window.HTTPStatus, time.Since(start).Milliseconds(), window.ErrorClass, window.Error)
		return false
	}

	// Skip rows already queued in earlier (overlapping) windows.
	fps := make([]string, len(window.Rows))
	for i, r := range window.Rows {
		fps[i] = logs.Fingerprint(fw.ID, stream.LogType, r, r.Occurrence)
	}
	known, err := a.store.KnownFingerprints(ctx, fw.ID, fps)
	if err != nil {
		return false
	}
	newRows := []logs.Row{}
	newFps := map[string]string{}
	for i, r := range window.Rows {
		if !known[fps[i]] {
			newRows = append(newRows, r)
			newFps[fps[i]] = logs.Normalize(r.Timestamp)
		}
	}

	var gap map[string]any
	if reimportFrom == "" && window.HasGap(watermark) {
		reason := "page_limit_reached"
		if window.ReachedEnd {
			reason = "log_rotated"
		}
		gap = map[string]any{"from": watermark, "to": window.Oldest, "reason": reason}
	}

	var rec *store.Record
	if len(newRows) > 0 || gap != nil {
		payload, _ := json.Marshal(map[string]any{
			"log_type": stream.LogType, "search_phrase": stream.SearchPhrase, "rows": newRows,
			"window": map[string]any{
				"newest": window.Newest, "oldest": window.Oldest, "complete": true,
				"anomalies": window.Anomalies, "watermark_before": watermark, "pages": window.Pages,
			},
			"gap": gap,
		})
		r, err := envelope(fw.ID, "log_rows", endpoint, opnsense.Result{ObservedAt: observedAt, HTTPStatus: 200, DurationMs: time.Since(start).Milliseconds()}, payload)
		if err != nil {
			return false
		}
		rec = &r
	}
	newWatermark := ""
	if reimportFrom == "" {
		newWatermark = window.Newest
	}
	if err := a.store.CommitLogWindow(ctx, rec, fw.ID, key, newWatermark, newFps); err != nil {
		a.log.Error("committing log window failed", "firewall_id", fw.ID, "stream", key, "error", err.Error())
		a.health.Set("store", "write_failed")
		return false
	}
	if rec != nil {
		a.signal(a.syncWake)
	}
	return true
}

func loadLocation(name string) *time.Location {
	if name == "" {
		return time.UTC
	}
	loc, err := time.LoadLocation(name)
	if err != nil {
		return time.UTC
	}
	return loc
}

// newUUID returns a random RFC 4122 version 4 UUID.
func newUUID() string {
	var b [16]byte
	_, _ = rand.Read(b[:])
	b[6] = (b[6] & 0x0f) | 0x40
	b[8] = (b[8] & 0x3f) | 0x80
	return fmt.Sprintf("%x-%x-%x-%x-%x", b[0:4], b[4:6], b[6:8], b[8:10], b[10:16])
}

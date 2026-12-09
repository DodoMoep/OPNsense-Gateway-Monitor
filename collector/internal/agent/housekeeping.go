package agent

import (
	"context"
	"encoding/json"
	"os"
	"sync"
	"time"
)

// housekeepingLoop enforces buffer limits (with explicit gap records), watches free disk
// space, checkpoints the WAL, prunes fingerprints and writes the health file.
func (a *Agent) housekeepingLoop(ctx context.Context) {
	tick := 0
	for {
		a.HousekeepingOnce(ctx, tick%10 == 0)
		tick++
		if !sleepCtx(ctx, time.Minute) {
			return
		}
	}
}

// HousekeepingOnce runs one maintenance round.
func (a *Agent) HousekeepingOnce(ctx context.Context, checkpoint bool) {
	maxBytes := int64(2048) << 20
	maxAge := 30 * 24 * time.Hour
	if c := a.Central(); c != nil {
		maxBytes = int64(c.Buffer.MaxMB) << 20
		maxAge = time.Duration(c.Buffer.MaxDays) * 24 * time.Hour
	}
	if dropped, err := a.store.EnforceLimits(ctx, maxBytes, maxAge, "buffer_limit"); err != nil {
		a.log.Error("enforcing buffer limits failed", "error", err.Error())
	} else if dropped > 0 {
		a.log.Error("buffer limit reached: oldest unsynchronized records dropped and reported as data gap", "records", dropped)
	}

	if free, ok := FreeDisk(a.rt.DataDir); ok && free < a.rt.MinFreeDiskBytes {
		st, _ := a.store.Stats(ctx)
		// Shrink the buffer by 10 % while the disk is (nearly) full.
		if dropped, err := a.store.EnforceLimits(ctx, st.BufferBytes*9/10, 0, "disk_full"); err == nil && dropped > 0 {
			a.log.Error("low disk space: records dropped and reported as data gap", "records", dropped, "free_bytes", free)
		}
		a.health.Set("disk", "low")
	} else if ok {
		a.health.Set("disk", "ok")
	}

	if err := a.store.Healthy(ctx); err != nil {
		a.health.Set("store", "corrupt")
		a.log.Error("database check failed", "error", err.Error())
	} else if a.health.Get("store") != "write_failed" {
		a.health.Set("store", "ok")
	}
	if checkpoint {
		_ = a.store.Checkpoint(ctx)
		if c := a.Central(); c != nil {
			before := a.now().Add(-72 * time.Hour).Format("2006-01-02T15:04:05")
			for _, fw := range c.Firewalls {
				_ = a.store.PruneFingerprints(ctx, fw.ID, before)
			}
		}
	}
	a.health.Write(a.health.Status(), nil)
}

// Health aggregates component states and persists them for the container healthcheck.
type Health struct {
	mu    sync.Mutex
	path  string
	state map[string]string
}

// NewHealth creates a health tracker writing to path.
func NewHealth(path string) *Health {
	return &Health{path: path, state: map[string]string{}}
}

// Set sets a component state.
func (h *Health) Set(component, value string) {
	h.mu.Lock()
	h.state[component] = value
	h.mu.Unlock()
}

// Get returns a component state.
func (h *Health) Get(component string) string {
	h.mu.Lock()
	defer h.mu.Unlock()
	return h.state[component]
}

// Status derives ok / degraded / failed.
func (h *Health) Status() string {
	h.mu.Lock()
	defer h.mu.Unlock()
	switch {
	case h.state["store"] == "corrupt":
		return "failed"
	case h.state["registration"] == "missing_token", h.state["registration"] == "rejected", h.state["server_auth"] == "rejected":
		return "failed"
	case h.state["disk"] == "low", h.state["store"] == "write_failed", h.state["server"] == "unreachable", h.state["clock"] == "skewed":
		return "degraded"
	}
	return "ok"
}

// Details returns a copy of the component states.
func (h *Health) Details() map[string]any {
	h.mu.Lock()
	defer h.mu.Unlock()
	out := map[string]any{}
	for k, v := range h.state {
		out[k] = v
	}
	return out
}

// Write persists the health file atomically.
func (h *Health) Write(status string, _ error) {
	data, _ := json.Marshal(map[string]any{"status": status, "time": time.Now().UTC().Format(time.RFC3339), "details": h.Details()})
	tmp := h.path + ".tmp"
	if os.WriteFile(tmp, data, 0o600) == nil {
		_ = os.Rename(tmp, h.path)
	}
}

// CheckHealthFile is used by the "healthcheck" subcommand (container HEALTHCHECK).
func CheckHealthFile(path string, maxAge time.Duration) (string, bool) {
	raw, err := os.ReadFile(path)
	if err != nil {
		return "no health file", false
	}
	var h struct {
		Status string `json:"status"`
		Time   string `json:"time"`
	}
	if json.Unmarshal(raw, &h) != nil {
		return "invalid health file", false
	}
	t, err := time.Parse(time.RFC3339, h.Time)
	if err != nil || time.Since(t) > maxAge {
		return "health file stale", false
	}
	return h.Status, h.Status != "failed" && h.Status != "stopped"
}

package agent

import (
	"context"
	"errors"
	"os"
	"runtime"
	"time"

	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/server"
	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/store"
)

func (a *Agent) heartbeatLoop(ctx context.Context) {
	failures := 0
	for {
		wait := 30 * time.Second
		if c := a.Central(); c != nil {
			wait = time.Duration(c.HeartbeatInterval) * time.Second
		}
		if a.Identity() != nil {
			if err := a.HeartbeatOnce(ctx); err != nil {
				failures++
				if errors.Is(err, server.ErrUnauthorized) {
					a.health.Set("server_auth", "rejected")
				}
				a.log.Warn("heartbeat failed (local collection continues)", "error", err.Error(), "failures", failures)
				a.health.Set("server", "unreachable")
			} else {
				failures = 0
				a.health.Set("server", "ok")
			}
		}
		if !sleepCtx(ctx, wait) {
			return
		}
	}
}

// HeartbeatOnce sends one heartbeat and applies the server's instructions.
func (a *Agent) HeartbeatOnce(ctx context.Context) error {
	st, err := a.store.Stats(ctx)
	if err != nil {
		return err
	}
	host, _ := os.Hostname()
	hb := server.Heartbeat{
		Version: a.version, Architecture: runtime.GOARCH, Hostname: host,
		UptimeSeconds:  int64(time.Since(a.started).Seconds()),
		PendingRecords: st.PendingRecords, BufferBytes: st.BufferBytes,
		Health: a.health.Status(), HealthDetails: a.health.Details(),
		Timestamp: a.now().Format(time.RFC3339),
	}
	if id := a.Identity(); id != nil {
		hb.CollectorUUID = id.UUID
	}
	if c := a.Central(); c != nil {
		hb.ConfigVersion = c.Version
		hb.FirewallCount = len(c.Firewalls)
	}
	if st.OldestPending != nil {
		v := st.OldestPending.Format(time.RFC3339)
		hb.OldestPendingAt = &v
	}
	if st.LastSyncAt != nil {
		v := st.LastSyncAt.Format(time.RFC3339)
		hb.LastSyncAt = &v
	}
	if free, ok := FreeDisk(a.rt.DataDir); ok {
		hb.FreeDiskBytes = &free
	}
	gaps, _ := a.store.UnreportedGaps(ctx, 100)
	gapIDs := make([]int64, 0, len(gaps))
	for _, g := range gaps {
		hb.DataGaps = append(hb.DataGaps, server.HeartbeatGap{FirewallID: g.FirewallID, DataType: g.DataType, From: toRFC3339(g.From), To: toRFC3339(g.To), Reason: g.Reason})
		gapIDs = append(gapIDs, g.ID)
	}
	reimports, _ := a.store.UnreportedReimports(ctx)
	reimportIDs := []string{}
	for id, fw := range reimports {
		// Stored as "<request-id>:<log type>"; the server clears the request by its id.
		base := id
		if i := lastColon(id); i > 0 {
			base = id[:i]
		}
		hb.CompletedReimports = append(hb.CompletedReimports, map[string]any{"id": base, "firewall_id": fw})
		reimportIDs = append(reimportIDs, id)
	}

	resp, err := a.srv.SendHeartbeat(ctx, hb)
	if err != nil {
		return err
	}
	_ = a.store.MarkGapsReported(ctx, gapIDs)
	_ = a.store.MarkReimportsReported(ctx, reimportIDs)

	if t, err := time.Parse(time.RFC3339, resp.ServerTime); err == nil {
		skew := a.now().Sub(t)
		if skew > 5*time.Second || skew < -5*time.Second {
			a.log.Warn("clock skew to server", "skew_ms", skew.Milliseconds())
			a.health.Set("clock", "skewed")
		} else {
			a.health.Set("clock", "ok")
		}
	}
	if c := a.Central(); c == nil || resp.ConfigVersion != c.Version {
		a.signal(a.configChanged)
	}
	if resp.RotateCredentials {
		if err := a.rotate(ctx); err != nil {
			a.log.Warn("credential rotation failed", "error", err.Error())
		}
	}
	return nil
}

func (a *Agent) rotate(ctx context.Context) error {
	token, err := a.srv.Rotate(ctx)
	if err != nil {
		return err
	}
	id := a.Identity()
	if id == nil {
		return errors.New("not registered")
	}
	// Persist first: the old token stays valid on the server until the new one is used.
	if err := a.saveIdentity(ctx, &Identity{UUID: id.UUID, AccessToken: token}); err != nil {
		return err
	}
	a.log.Info("credentials rotated")
	return nil
}

func toRFC3339(ts string) string {
	if ts == "" {
		return ""
	}
	if t, err := time.Parse(store.TimeFormat, ts); err == nil {
		return t.Format(time.RFC3339)
	}
	return ts
}

func lastColon(s string) int {
	for i := len(s) - 1; i >= 0; i-- {
		if s[i] == ':' {
			return i
		}
	}
	return -1
}

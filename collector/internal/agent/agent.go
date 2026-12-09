// Package agent orchestrates the collector: identity, central configuration, local polling,
// buffering, synchronization and heartbeats. Local collection never depends on the central
// server being reachable (brief section 17).
package agent

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"log/slog"
	"math/rand/v2"
	"os"
	"path/filepath"
	"runtime"
	"sync"
	"time"

	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/config"
	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/secrets"
	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/server"
	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/store"
)

const (
	keyIdentity   = "identity"
	keyConfig     = "config"
	keyConfigETag = "config_etag"
)

// Identity is the permanent collector identity (stored encrypted).
type Identity struct {
	UUID        string `json:"uuid"`
	AccessToken string `json:"access_token"`
}

// Agent is the running collector.
type Agent struct {
	rt      config.Runtime
	store   *store.Store
	box     *secrets.Box
	srv     *server.Client
	log     *slog.Logger
	version string
	started time.Time
	now     func() time.Time

	mu       sync.RWMutex
	identity *Identity
	central  *config.Central

	configChanged chan struct{}
	syncWake      chan struct{}
	health        *Health
}

// New creates an agent.
func New(rt config.Runtime, st *store.Store, box *secrets.Box, srv *server.Client, log *slog.Logger, version string) *Agent {
	return &Agent{
		rt: rt, store: st, box: box, srv: srv, log: log, version: version,
		started: time.Now(), now: func() time.Time { return time.Now().UTC() },
		configChanged: make(chan struct{}, 1),
		syncWake:      make(chan struct{}, 1),
		health:        NewHealth(filepath.Join(rt.DataDir, "health.json")),
	}
}

// Run blocks until ctx is cancelled.
func (a *Agent) Run(ctx context.Context) error {
	if err := a.loadState(ctx); err != nil {
		return err
	}
	var wg sync.WaitGroup
	start := func(name string, fn func(context.Context)) {
		wg.Add(1)
		go func() {
			defer wg.Done()
			defer func() {
				if r := recover(); r != nil {
					a.log.Error("goroutine panic", "component", name, "panic", fmt.Sprint(r))
				}
			}()
			fn(ctx)
		}()
	}

	start("registration", a.registrationLoop)
	start("config", a.configLoop)
	start("pollers", a.pollerManager)
	start("heartbeat", a.heartbeatLoop)
	start("sync", a.syncLoop)
	start("housekeeping", a.housekeepingLoop)

	<-ctx.Done()
	wg.Wait()
	a.health.Write("stopped", nil)
	return nil
}

func (a *Agent) loadState(ctx context.Context) error {
	if sealed, err := a.store.Get(ctx, keyIdentity); err != nil {
		return err
	} else if sealed != nil {
		raw, err := a.box.Open(sealed, keyIdentity)
		if err != nil {
			return fmt.Errorf("cannot decrypt identity (wrong COLLECTOR_ENCRYPTION_KEY?): %w", err)
		}
		var id Identity
		if err := json.Unmarshal(raw, &id); err != nil {
			return err
		}
		a.setIdentity(&id)
	}
	if sealed, err := a.store.Get(ctx, keyConfig); err != nil {
		return err
	} else if sealed != nil {
		raw, err := a.box.Open(sealed, keyConfig)
		if err != nil {
			return fmt.Errorf("cannot decrypt configuration: %w", err)
		}
		var c config.Central
		if err := json.Unmarshal(raw, &c); err != nil {
			return err
		}
		c.Defaults()
		a.mu.Lock()
		a.central = &c
		a.mu.Unlock()
		a.log.Info("loaded last valid configuration", "version", c.Version, "firewalls", len(c.Firewalls))
	}
	return nil
}

func (a *Agent) setIdentity(id *Identity) {
	a.mu.Lock()
	a.identity = id
	a.mu.Unlock()
	a.srv.SetToken(id.AccessToken)
}

// Identity returns the current identity (nil if not registered).
func (a *Agent) Identity() *Identity {
	a.mu.RLock()
	defer a.mu.RUnlock()
	return a.identity
}

// Central returns the current central configuration (nil if none yet).
func (a *Agent) Central() *config.Central {
	a.mu.RLock()
	defer a.mu.RUnlock()
	return a.central
}

func (a *Agent) saveIdentity(ctx context.Context, id *Identity) error {
	raw, _ := json.Marshal(id)
	sealed, err := a.box.Seal(raw, keyIdentity)
	if err != nil {
		return err
	}
	if err := a.store.Put(ctx, keyIdentity, sealed); err != nil {
		return err
	}
	a.setIdentity(id)
	return nil
}

// registrationLoop registers once using the one-time token; retries with backoff while the
// server is unreachable. An existing identity always wins over COLLECTOR_TOKEN.
func (a *Agent) registrationLoop(ctx context.Context) {
	if a.Identity() != nil {
		return
	}
	if a.rt.RegistrationToken == "" {
		a.log.Error("not registered and no COLLECTOR_TOKEN supplied; create a registration token in the server UI")
		a.health.Set("registration", "missing_token")
		return
	}
	host, _ := os.Hostname()
	attempt := 0
	for {
		resp, err := a.srv.Register(ctx, server.RegisterRequest{
			RegistrationToken: a.rt.RegistrationToken, Hostname: host, Version: a.version, Architecture: runtime.GOARCH,
		})
		if err == nil {
			if err := a.saveIdentity(ctx, &Identity{UUID: resp.CollectorUUID, AccessToken: resp.AccessToken}); err != nil {
				a.log.Error("storing identity failed", "error", err)
				return
			}
			a.log.Info("registered", "collector_uuid", resp.CollectorUUID)
			a.health.Set("registration", "ok")
			a.signal(a.configChanged)
			return
		}
		var apiErr *server.APIError
		if errors.Is(err, server.ErrUnauthorized) || (errors.As(err, &apiErr) && !apiErr.Retryable()) {
			a.log.Error("registration rejected; issue a new registration token", "error", err.Error())
			a.health.Set("registration", "rejected")
			if !sleepCtx(ctx, 5*time.Minute) {
				return
			}
			continue
		}
		attempt++
		a.log.Warn("registration failed, retrying", "error", err.Error(), "attempt", attempt)
		if !sleepCtx(ctx, Backoff(attempt, 5*time.Second, 5*time.Minute)) {
			return
		}
	}
}

// configLoop fetches the central configuration periodically and on demand; the last valid
// configuration is persisted encrypted so polling continues offline and after restarts.
func (a *Agent) configLoop(ctx context.Context) {
	interval := 60 * time.Second
	failures := 0
	for {
		wait := interval
		if c := a.Central(); c != nil {
			wait = time.Duration(c.ConfigCheckInterval) * time.Second
		}
		if a.Identity() != nil {
			if err := a.refreshConfig(ctx); err != nil && !errors.Is(err, server.ErrNotModified) {
				failures++
				a.log.Warn("configuration check failed (using last valid configuration)", "error", err.Error())
				wait = Backoff(failures, 5*time.Second, wait)
			} else {
				failures = 0
			}
		}
		select {
		case <-ctx.Done():
			return
		case <-time.After(wait):
		case <-a.configChanged:
		}
	}
}

func (a *Agent) refreshConfig(ctx context.Context) error {
	etag, _ := a.store.Get(ctx, keyConfigETag)
	if a.Central() == nil {
		etag = nil
	}
	data, newTag, err := a.srv.Configuration(ctx, string(etag))
	if err != nil {
		if errors.Is(err, server.ErrUnauthorized) {
			a.health.Set("server_auth", "rejected")
		}
		return err
	}
	var c config.Central
	if err := json.Unmarshal(data, &c); err != nil {
		return fmt.Errorf("invalid configuration: %w", err)
	}
	if c.ProtocolVersion != 0 && c.ProtocolVersion != server.ProtocolVersion {
		return fmt.Errorf("server protocol %d not supported", c.ProtocolVersion)
	}
	c.Defaults()
	sealed, err := a.box.Seal(data, keyConfig)
	if err != nil {
		return err
	}
	if err := a.store.Put(ctx, keyConfig, sealed); err != nil {
		return err
	}
	_ = a.store.Put(ctx, keyConfigETag, []byte(newTag))
	a.mu.Lock()
	old := a.central
	a.central = &c
	a.mu.Unlock()
	a.health.Set("server_auth", "ok")
	if old == nil || old.Version != c.Version {
		a.log.Info("configuration applied", "version", c.Version, "firewalls", len(c.Firewalls))
	}
	return nil
}

func (a *Agent) signal(ch chan struct{}) {
	select {
	case ch <- struct{}{}:
	default:
	}
}

// Backoff returns an exponential delay with full jitter in [d/2, d].
func Backoff(attempt int, base, max time.Duration) time.Duration {
	if attempt < 1 {
		attempt = 1
	}
	d := base
	for i := 1; i < attempt && d < max; i++ {
		d *= 2
	}
	if d > max {
		d = max
	}
	half := d / 2
	return half + time.Duration(rand.Int64N(int64(half)+1))
}

func sleepCtx(ctx context.Context, d time.Duration) bool {
	t := time.NewTimer(d)
	defer t.Stop()
	select {
	case <-ctx.Done():
		return false
	case <-t.C:
		return true
	}
}

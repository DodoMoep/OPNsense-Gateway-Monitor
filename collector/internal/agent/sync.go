package agent

import (
	"context"
	"encoding/json"
	"errors"
	"sync"
	"time"

	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/server"
)

// syncLoop uploads buffered records with at-least-once semantics: a batch keeps its id until
// the server confirms durable storage; only then the records are deleted locally.
func (a *Agent) syncLoop(ctx context.Context) {
	var inflight sync.Map
	var wg sync.WaitGroup
	parallel := 1
	if c := a.Central(); c != nil {
		parallel = c.Sync.Parallelism
	}
	for i := 0; i < parallel; i++ {
		wg.Add(1)
		go func() {
			defer wg.Done()
			a.syncWorker(ctx, &inflight)
		}()
	}
	wg.Wait()
}

func (a *Agent) syncWorker(ctx context.Context, inflight *sync.Map) {
	failures := 0
	for {
		if ctx.Err() != nil {
			return
		}
		wait := 2 * time.Second
		if a.Identity() != nil {
			sent, err := a.SyncOnce(ctx, inflight)
			switch {
			case err == nil && sent:
				failures = 0
				continue // drain the backlog quickly
			case err == nil:
				wait = 5 * time.Second
			case errors.Is(err, server.ErrUnauthorized):
				a.health.Set("server_auth", "rejected")
				wait = time.Minute
			default:
				failures++
				wait = Backoff(failures, 2*time.Second, 5*time.Minute)
			}
		}
		select {
		case <-ctx.Done():
			return
		case <-time.After(wait):
		case <-a.syncWake:
		}
	}
}

// SyncOnce sends at most one batch. It returns whether a batch was acknowledged.
func (a *Agent) SyncOnce(ctx context.Context, inflight *sync.Map) (bool, error) {
	size := 500
	if c := a.Central(); c != nil {
		size = c.Sync.BatchSize
	}
	exclude := map[string]bool{}
	inflight.Range(func(k, _ any) bool {
		exclude[k.(string)] = true
		return true
	})

	batch, err := a.store.NextBatch(ctx, newUUID, size, exclude)
	if err != nil || batch == nil {
		return false, err
	}
	if _, loaded := inflight.LoadOrStore(batch.ID, true); loaded {
		return false, nil
	}
	defer inflight.Delete(batch.ID)

	req := server.BatchRequest{BatchID: batch.ID}
	for _, r := range batch.Records {
		req.Records = append(req.Records, json.RawMessage(r.Body))
	}
	resp, err := a.srv.SendBatch(ctx, req)
	if err != nil {
		next := a.now().Add(Backoff(batch.Attempts+1, 2*time.Second, 5*time.Minute))
		_ = a.store.Fail(ctx, batch.ID, err.Error(), next)
		a.log.Warn("batch upload failed; will retry with the same batch id", "batch_id", batch.ID, "records", len(batch.Records), "error", err.Error())
		return false, err
	}
	if resp.Rejected > 0 {
		// Rejected records are reported by the server and in the batch history; they would be
		// rejected again on retry, so the batch is acknowledged.
		a.log.Error("server rejected records", "batch_id", batch.ID, "rejected", resp.Rejected, "errors", resp.Errors)
	}
	if err := a.store.Ack(ctx, batch.ID); err != nil {
		return false, err
	}
	a.log.Debug("batch acknowledged", "batch_id", batch.ID, "accepted", resp.Accepted, "duplicates", resp.Duplicates)
	return true, nil
}

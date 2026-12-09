// Package server implements the collector side of protocol v1 (outbound HTTPS only).
package server

import (
	"bytes"
	"compress/gzip"
	"context"
	"crypto/tls"
	"crypto/x509"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"strings"
	"time"
)

// ProtocolVersion of this collector.
const ProtocolVersion = 1

// ErrUnauthorized means the access token was rejected (revoked / disabled collector).
var ErrUnauthorized = errors.New("collector credentials rejected")

// ErrNotModified is returned when the configuration did not change (ETag).
var ErrNotModified = errors.New("configuration not modified")

// APIError carries the server's uniform error body.
type APIError struct {
	Status  int
	Code    string
	Message string
}

func (e *APIError) Error() string {
	return fmt.Sprintf("server HTTP %d: %s %s", e.Status, e.Code, e.Message)
}

// Retryable reports whether the request may succeed later.
func (e *APIError) Retryable() bool { return e.Status == 429 || e.Status >= 500 || e.Status == 408 }

// Client talks to the central server.
type Client struct {
	base      string
	http      *http.Client
	token     string
	userAgent string
}

// NewClient builds a client with optional custom CA.
func NewClient(baseURL, caFile string, timeout time.Duration, insecure bool, version string) (*Client, error) {
	tlsCfg := &tls.Config{MinVersion: tls.VersionTLS12}
	if caFile != "" {
		pem, err := os.ReadFile(caFile)
		if err != nil {
			return nil, fmt.Errorf("read SERVER_CA_FILE: %w", err)
		}
		pool, err := x509.SystemCertPool()
		if err != nil || pool == nil {
			pool = x509.NewCertPool()
		}
		if !pool.AppendCertsFromPEM(pem) {
			return nil, errors.New("SERVER_CA_FILE contains no certificate")
		}
		tlsCfg.RootCAs = pool
	}
	if insecure {
		tlsCfg.InsecureSkipVerify = true
	}
	transport := http.DefaultTransport.(*http.Transport).Clone()
	transport.TLSClientConfig = tlsCfg
	return &Client{
		base: strings.TrimRight(baseURL, "/"),
		http: &http.Client{
			Transport: transport,
			Timeout:   timeout,
			// Bearer tokens must not follow redirects to other origins.
			CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
		},
		userAgent: "ogm-collector/" + version,
	}, nil
}

// SetToken sets the access token.
func (c *Client) SetToken(token string) { c.token = token }

func (c *Client) do(ctx context.Context, method, path string, body any, gz bool, headers map[string]string) (*http.Response, []byte, error) {
	var reader io.Reader
	if body != nil {
		raw, err := json.Marshal(body)
		if err != nil {
			return nil, nil, err
		}
		if gz {
			var buf bytes.Buffer
			zw := gzip.NewWriter(&buf)
			if _, err := zw.Write(raw); err != nil {
				return nil, nil, err
			}
			if err := zw.Close(); err != nil {
				return nil, nil, err
			}
			raw = buf.Bytes()
		}
		reader = bytes.NewReader(raw)
	}
	req, err := http.NewRequestWithContext(ctx, method, c.base+path, reader)
	if err != nil {
		return nil, nil, err
	}
	req.Header.Set("Accept", "application/json")
	req.Header.Set("User-Agent", c.userAgent)
	if body != nil {
		req.Header.Set("Content-Type", "application/json")
		if gz {
			req.Header.Set("Content-Encoding", "gzip")
		}
	}
	if c.token != "" {
		req.Header.Set("Authorization", "Bearer "+c.token)
	}
	for k, v := range headers {
		req.Header.Set(k, v)
	}
	resp, err := c.http.Do(req)
	if err != nil {
		return nil, nil, err
	}
	defer resp.Body.Close()
	data, err := io.ReadAll(io.LimitReader(resp.Body, 64<<20))
	if err != nil {
		return resp, nil, err
	}
	if resp.StatusCode == http.StatusNotModified {
		return resp, data, ErrNotModified
	}
	if resp.StatusCode == http.StatusUnauthorized || resp.StatusCode == http.StatusForbidden {
		return resp, data, ErrUnauthorized
	}
	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		apiErr := &APIError{Status: resp.StatusCode}
		var envelope struct {
			Error struct {
				Code    string `json:"code"`
				Message string `json:"message"`
			} `json:"error"`
		}
		if json.Unmarshal(data, &envelope) == nil {
			apiErr.Code, apiErr.Message = envelope.Error.Code, envelope.Error.Message
		}
		return resp, data, apiErr
	}
	return resp, data, nil
}

// RegisterRequest is sent once with the registration token.
type RegisterRequest struct {
	RegistrationToken string `json:"registration_token"`
	Hostname          string `json:"hostname"`
	Version           string `json:"version"`
	Architecture      string `json:"architecture"`
	ProtocolVersion   int    `json:"protocol_version"`
}

// RegisterResponse contains the permanent identity.
type RegisterResponse struct {
	CollectorUUID     string `json:"collector_uuid"`
	AccessToken       string `json:"access_token"`
	HeartbeatInterval int    `json:"heartbeat_interval"`
	ServerTime        string `json:"server_time"`
}

// Register exchanges the one-time token for permanent credentials.
func (c *Client) Register(ctx context.Context, req RegisterRequest) (*RegisterResponse, error) {
	req.ProtocolVersion = ProtocolVersion
	saved := c.token
	c.token = ""
	defer func() { c.token = saved }()
	_, data, err := c.do(ctx, http.MethodPost, "/api/v1/collector/register", req, false, nil)
	if err != nil {
		return nil, err
	}
	var out RegisterResponse
	if err := json.Unmarshal(data, &out); err != nil || out.AccessToken == "" {
		return nil, errors.New("invalid register response")
	}
	return &out, nil
}

// Configuration fetches the central configuration. It returns ErrNotModified if etag matches.
func (c *Client) Configuration(ctx context.Context, etag string) ([]byte, string, error) {
	headers := map[string]string{}
	if etag != "" {
		headers["If-None-Match"] = etag
	}
	resp, data, err := c.do(ctx, http.MethodGet, "/api/v1/collector/configuration", nil, false, headers)
	if err != nil {
		return nil, etag, err
	}
	return data, resp.Header.Get("ETag"), nil
}

// HeartbeatGap reports explicit data loss.
type HeartbeatGap struct {
	FirewallID *int64 `json:"firewall_id,omitempty"`
	DataType   string `json:"data_type"`
	From       string `json:"from"`
	To         string `json:"to,omitempty"`
	Reason     string `json:"reason"`
}

// Heartbeat payload (brief section 17).
type Heartbeat struct {
	CollectorUUID      string           `json:"collector_uuid,omitempty"`
	Version            string           `json:"version"`
	ProtocolVersion    int              `json:"protocol_version"`
	Architecture       string           `json:"architecture"`
	Hostname           string           `json:"hostname"`
	UptimeSeconds      int64            `json:"uptime_seconds"`
	ConfigVersion      int              `json:"config_version"`
	FirewallCount      int              `json:"firewall_count"`
	PendingRecords     int64            `json:"pending_records"`
	BufferBytes        int64            `json:"buffer_bytes"`
	OldestPendingAt    *string          `json:"oldest_pending_at"`
	LastSyncAt         *string          `json:"last_sync_at"`
	FreeDiskBytes      *int64           `json:"free_disk_bytes,omitempty"`
	Health             string           `json:"health"`
	HealthDetails      map[string]any   `json:"health_details,omitempty"`
	Timestamp          string           `json:"timestamp"`
	DataGaps           []HeartbeatGap   `json:"data_gaps,omitempty"`
	CompletedReimports []map[string]any `json:"completed_reimports,omitempty"`
}

// HeartbeatResponse instructs the collector.
type HeartbeatResponse struct {
	ServerTime        string `json:"server_time"`
	ConfigVersion     int    `json:"config_version"`
	RotateCredentials bool   `json:"rotate_credentials"`
	ClockSkewMs       *int64 `json:"clock_skew_ms"`
}

// SendHeartbeat posts the heartbeat.
func (c *Client) SendHeartbeat(ctx context.Context, hb Heartbeat) (*HeartbeatResponse, error) {
	hb.ProtocolVersion = ProtocolVersion
	_, data, err := c.do(ctx, http.MethodPost, "/api/v1/collector/heartbeat", hb, false, nil)
	if err != nil {
		return nil, err
	}
	var out HeartbeatResponse
	if err := json.Unmarshal(data, &out); err != nil {
		return nil, errors.New("invalid heartbeat response")
	}
	return &out, nil
}

// BatchRequest carries records (raw JSON envelopes).
type BatchRequest struct {
	BatchID string            `json:"batch_id"`
	Records []json.RawMessage `json:"records"`
}

// BatchResponse is the durable acknowledgement.
type BatchResponse struct {
	BatchID    string `json:"batch_id"`
	Status     string `json:"status"`
	Accepted   int    `json:"accepted"`
	Duplicates int    `json:"duplicates"`
	Rejected   int    `json:"rejected"`
	Errors     []struct {
		RecordID string `json:"record_id"`
		Error    string `json:"error"`
	} `json:"errors"`
}

// SendBatch uploads a batch (gzip). A "processed" status means durably stored.
func (c *Client) SendBatch(ctx context.Context, b BatchRequest) (*BatchResponse, error) {
	_, data, err := c.do(ctx, http.MethodPost, "/api/v1/collector/batches", b, true, nil)
	if err != nil {
		return nil, err
	}
	var out BatchResponse
	if err := json.Unmarshal(data, &out); err != nil {
		return nil, errors.New("invalid batch response")
	}
	if out.Status != "processed" || out.BatchID != b.BatchID {
		return nil, fmt.Errorf("batch not confirmed (status %q)", out.Status)
	}
	return &out, nil
}

// Rotate obtains a new access token.
func (c *Client) Rotate(ctx context.Context) (string, error) {
	_, data, err := c.do(ctx, http.MethodPost, "/api/v1/collector/credentials/rotate", map[string]any{}, false, nil)
	if err != nil {
		return "", err
	}
	var out struct {
		AccessToken string `json:"access_token"`
	}
	if err := json.Unmarshal(data, &out); err != nil || out.AccessToken == "" {
		return "", errors.New("invalid rotate response")
	}
	return out.AccessToken, nil
}

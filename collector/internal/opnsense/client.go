// Package opnsense is the read-only OPNsense API adapter of the collector. It mirrors
// server/app/OpnSense: fixed endpoint catalogue, no redirects, custom CA, error classes and
// structural response validation (HTTP 200 alone is not success).
package opnsense

import (
	"bytes"
	"context"
	"crypto/tls"
	"crypto/x509"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"strings"
	"time"
)

// Endpoint kinds equal the observation record kinds (ADR-0002).
const (
	GatewayStatus   = "gateway_status"
	Routes          = "routes"
	GatewayLog      = "gateway_log"
	SystemLog       = "system_log"
	GatewayConfig   = "gateway_config"
	RoutingSettings = "routing_settings"
	GroupConfig     = "group_config"
)

// Endpoints lists all supported functions in display order.
var Endpoints = []string{GatewayStatus, Routes, GatewayLog, SystemLog, GatewayConfig, RoutingSettings, GroupConfig}

type endpointDef struct {
	Method string
	Path   string
}

var catalogue = map[string]endpointDef{
	GatewayStatus:   {http.MethodGet, "/api/routes/gateway/status"},
	Routes:          {http.MethodGet, "/api/diagnostics/interface/get_routes"},
	GatewayLog:      {http.MethodPost, "/api/diagnostics/log/core/gateways"},
	SystemLog:       {http.MethodPost, "/api/diagnostics/log/core/system"},
	GatewayConfig:   {http.MethodGet, "/api/routing/settings/search_gateway"},
	RoutingSettings: {http.MethodGet, "/api/routing/settings/get"},
	GroupConfig:     {http.MethodGet, "/api/routing/group_settings/search"},
}

// Error classes (same values as server ErrorClass).
const (
	ErrNetwork     = "network_error"
	ErrTimeout     = "timeout"
	ErrTLS         = "tls_error"
	ErrAuth        = "auth_error"
	ErrForbidden   = "forbidden"
	ErrUnsupported = "unsupported"
	ErrRateLimited = "rate_limited"
	ErrServer      = "server_error"
	ErrRedirect    = "redirect"
	ErrFormat      = "format_error"
	ErrAPI         = "api_error"
	ErrConfig      = "config_error"
)

// Target describes one firewall API.
type Target struct {
	BaseURL          string
	APIKey           string
	APISecret        string
	VerifyTLS        bool
	AllowInsecureTLS bool
	CACertificate    string
	Timeout          time.Duration
}

// Result of one call.
type Result struct {
	Endpoint   string
	ObservedAt time.Time
	HTTPStatus int
	DurationMs int64
	Payload    json.RawMessage
	ErrorClass string
	Error      string
}

// OK reports a validated success.
func (r Result) OK() bool { return r.ErrorClass == "" }

// Client talks to one firewall.
type Client struct {
	target Target
	http   *http.Client
	maxLen int64
}

// NewClient builds a client with TLS settings and redirect protection.
func NewClient(t Target) (*Client, error) {
	if t.Timeout <= 0 {
		t.Timeout = 15 * time.Second
	}
	u, err := url.Parse(t.BaseURL)
	if err != nil || (u.Scheme != "https" && u.Scheme != "http") || u.Host == "" || u.User != nil {
		return nil, fmt.Errorf("invalid base url")
	}
	tlsCfg := &tls.Config{MinVersion: tls.VersionTLS12}
	if t.CACertificate != "" {
		pool := x509.NewCertPool()
		if !pool.AppendCertsFromPEM([]byte(t.CACertificate)) {
			return nil, fmt.Errorf("invalid CA certificate")
		}
		tlsCfg.RootCAs = pool
	}
	if !t.VerifyTLS && t.AllowInsecureTLS {
		tlsCfg.InsecureSkipVerify = true // explicitly allowed per firewall (warning shown in UI)
	}
	transport := &http.Transport{
		Proxy:                 nil,
		DialContext:           (&net.Dialer{Timeout: 5 * time.Second, KeepAlive: 30 * time.Second}).DialContext,
		TLSClientConfig:       tlsCfg,
		TLSHandshakeTimeout:   10 * time.Second,
		ResponseHeaderTimeout: t.Timeout,
		MaxIdleConns:          4,
		IdleConnTimeout:       90 * time.Second,
	}
	return &Client{
		target: t,
		maxLen: 16 << 20,
		http: &http.Client{
			Transport: transport,
			Timeout:   t.Timeout,
			// Never follow redirects: credentials must not be forwarded.
			CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
		},
	}, nil
}

// Call executes one endpoint. body is used for POST endpoints only.
func (c *Client) Call(ctx context.Context, endpoint string, body any) Result {
	start := time.Now()
	res := Result{Endpoint: endpoint, ObservedAt: start.UTC().Truncate(time.Second)}
	def, ok := catalogue[endpoint]
	if !ok {
		res.ErrorClass, res.Error = ErrConfig, "unknown endpoint"
		return res
	}
	if c.target.APIKey == "" || c.target.APISecret == "" {
		res.ErrorClass, res.Error = ErrConfig, "missing API credentials"
		return res
	}
	var reader io.Reader
	if def.Method == http.MethodPost {
		if body == nil {
			body = map[string]any{}
		}
		b, _ := json.Marshal(body)
		reader = bytes.NewReader(b)
	}
	req, err := http.NewRequestWithContext(ctx, def.Method, strings.TrimRight(c.target.BaseURL, "/")+def.Path, reader)
	if err != nil {
		res.ErrorClass, res.Error = ErrConfig, "request build failed"
		return res
	}
	req.SetBasicAuth(c.target.APIKey, c.target.APISecret)
	req.Header.Set("Accept", "application/json")
	if reader != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	resp, err := c.http.Do(req)
	res.DurationMs = time.Since(start).Milliseconds()
	if err != nil {
		res.ErrorClass, res.Error = ClassifyTransport(err), sanitize(err.Error())
		return res
	}
	defer resp.Body.Close()
	res.HTTPStatus = resp.StatusCode
	if class := ClassifyStatus(resp.StatusCode); class != "" {
		_, _ = io.Copy(io.Discard, io.LimitReader(resp.Body, 64<<10))
		res.ErrorClass, res.Error = class, fmt.Sprintf("HTTP %d", resp.StatusCode)
		return res
	}
	raw, err := io.ReadAll(io.LimitReader(resp.Body, c.maxLen+1))
	if err != nil {
		res.ErrorClass, res.Error = ClassifyTransport(err), sanitize(err.Error())
		return res
	}
	if int64(len(raw)) > c.maxLen {
		res.ErrorClass, res.Error = ErrFormat, "response too large"
		return res
	}
	payload, class, msg := Validate(endpoint, raw)
	if class != "" {
		res.ErrorClass, res.Error = class, msg
		return res
	}
	res.Payload = payload
	return res
}

// Logs queries one page of a log (brief section 10).
func (c *Client) Logs(ctx context.Context, logType string, page, rowCount int, phrase string) Result {
	endpoint := GatewayLog
	if logType == "system" {
		endpoint = SystemLog
	}
	return c.Call(ctx, endpoint, map[string]any{
		"current": page, "rowCount": rowCount, "sort": map[string]any{}, "searchPhrase": phrase,
	})
}

// ClassifyStatus maps HTTP status codes to error classes ("" = success range).
func ClassifyStatus(status int) string {
	switch {
	case status == 401:
		return ErrAuth
	case status == 403:
		return ErrForbidden
	case status == 404:
		return ErrUnsupported
	case status == 429:
		return ErrRateLimited
	case status >= 300 && status < 400:
		return ErrRedirect
	case status >= 500:
		return ErrServer
	case status >= 400:
		return ErrAPI
	}
	return ""
}

// ClassifyTransport distinguishes timeouts, TLS and other network errors.
func ClassifyTransport(err error) string {
	var netErr net.Error
	if errors.As(err, &netErr) && netErr.Timeout() || errors.Is(err, context.DeadlineExceeded) {
		return ErrTimeout
	}
	var certErr *tls.CertificateVerificationError
	var unknownAuth x509.UnknownAuthorityError
	var hostErr x509.HostnameError
	var recordErr tls.RecordHeaderError
	if errors.As(err, &certErr) || errors.As(err, &unknownAuth) || errors.As(err, &hostErr) || errors.As(err, &recordErr) {
		return ErrTLS
	}
	msg := strings.ToLower(err.Error())
	if strings.Contains(msg, "tls") || strings.Contains(msg, "x509") || strings.Contains(msg, "certificate") {
		return ErrTLS
	}
	return ErrNetwork
}

func sanitize(msg string) string {
	// Strip URLs (could contain host details) and limit length.
	fields := strings.Fields(msg)
	for i, f := range fields {
		if strings.HasPrefix(f, "http://") || strings.HasPrefix(f, "https://") || strings.HasPrefix(f, "\"http") {
			fields[i] = "[url]"
		}
	}
	out := strings.Join(fields, " ")
	if len(out) > 300 {
		out = out[:300]
	}
	return out
}

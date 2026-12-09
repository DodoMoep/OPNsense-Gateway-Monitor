package opnsense

import (
	"context"
	"encoding/pem"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync/atomic"
	"testing"
	"time"
)

func fixture(t *testing.T, rel string) []byte {
	t.Helper()
	b, err := os.ReadFile(filepath.Join("..", "..", "..", "test-fixtures", "opnsense", rel))
	if err != nil {
		t.Fatal(err)
	}
	return b
}

func target(url string) Target {
	return Target{BaseURL: url, APIKey: "key", APISecret: "secret", VerifyTLS: true, Timeout: 2 * time.Second}
}

func TestStatusWithBasicAuth(t *testing.T) {
	body := fixture(t, "real-26.7/logs-and-status/GatewayStatus.json")
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		u, p, ok := r.BasicAuth()
		if !ok || u != "key" || p != "secret" || r.Method != http.MethodGet || r.URL.Path != "/api/routes/gateway/status" {
			w.WriteHeader(401)
			return
		}
		_, _ = w.Write(body)
	}))
	defer srv.Close()
	c, err := NewClient(target(srv.URL))
	if err != nil {
		t.Fatal(err)
	}
	res := c.Call(context.Background(), GatewayStatus, nil)
	if !res.OK() || res.HTTPStatus != 200 || !strings.Contains(string(res.Payload), "WAN1_DHCP") {
		t.Fatalf("unexpected %+v", res)
	}
}

func TestErrorClasses(t *testing.T) {
	cases := map[string]struct {
		status int
		body   string
		class  string
	}{
		"401":           {401, "", ErrAuth},
		"403":           {403, "", ErrForbidden},
		"404":           {404, `{"errorMessage":"Endpoint not found"}`, ErrUnsupported},
		"429":           {429, "", ErrRateLimited},
		"500":           {500, "", ErrServer},
		"html":          {200, "<html>login</html>", ErrFormat},
		"error body":    {200, `{"errorMessage":"Endpoint not found"}`, ErrAPI},
		"missing items": {200, `{"status":"ok"}`, ErrFormat},
		"empty":         {200, "", ErrFormat},
	}
	for name, tc := range cases {
		t.Run(name, func(t *testing.T) {
			srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
				w.WriteHeader(tc.status)
				_, _ = w.Write([]byte(tc.body))
			}))
			defer srv.Close()
			c, _ := NewClient(target(srv.URL))
			if res := c.Call(context.Background(), GatewayStatus, nil); res.ErrorClass != tc.class {
				t.Fatalf("got %q want %q", res.ErrorClass, tc.class)
			}
		})
	}
}

func TestRedirectsAreNotFollowed(t *testing.T) {
	var hit atomic.Int32
	evil := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		hit.Add(1)
		w.WriteHeader(200)
	}))
	defer evil.Close()
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, evil.URL+"/steal", http.StatusFound)
	}))
	defer srv.Close()
	c, _ := NewClient(target(srv.URL))
	res := c.Call(context.Background(), GatewayStatus, nil)
	if res.ErrorClass != ErrRedirect || hit.Load() != 0 {
		t.Fatalf("redirect followed: %+v hits=%d", res, hit.Load())
	}
}

func TestBOMEmptyKeysAndUnknownFieldsAreTolerated(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		_, _ = w.Write([]byte("\xef\xbb\xbf{\"items\":[{\"name\":\"A\",\"\":\"x\",\"new\":1}],\"status\":\"ok\"}"))
	}))
	defer srv.Close()
	c, _ := NewClient(target(srv.URL))
	if res := c.Call(context.Background(), GatewayStatus, nil); !res.OK() {
		t.Fatalf("%+v", res)
	}
}

func TestLogQueryBodyAndPost(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		b, _ := io.ReadAll(r.Body)
		body := string(b)
		if r.Method != http.MethodPost || !strings.Contains(body, `"searchPhrase":"ALERT"`) || !strings.Contains(body, `"rowCount":100`) || !strings.Contains(body, `"sort":{}`) {
			w.WriteHeader(400)
			return
		}
		_, _ = w.Write(fixture(t, "real-26.7/logs-and-status/gateways_limit_10.json"))
	}))
	defer srv.Close()
	c, _ := NewClient(target(srv.URL))
	if res := c.Logs(context.Background(), "gateways", 1, 100, "ALERT"); !res.OK() {
		t.Fatalf("%+v", res)
	}
}

func TestTLSVerificationAndCustomCA(t *testing.T) {
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		_, _ = w.Write([]byte(`{"items":[]}`))
	}))
	defer srv.Close()

	c, _ := NewClient(target(srv.URL))
	if res := c.Call(context.Background(), GatewayStatus, nil); res.ErrorClass != ErrTLS {
		t.Fatalf("expected tls error, got %+v", res)
	}

	pemCert := string(pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: srv.Certificate().Raw}))
	tg := target(srv.URL)
	tg.CACertificate = pemCert
	c, err := NewClient(tg)
	if err != nil {
		t.Fatal(err)
	}
	if res := c.Call(context.Background(), GatewayStatus, nil); !res.OK() {
		t.Fatalf("custom CA failed: %+v", res)
	}

	insecure := target(srv.URL)
	insecure.VerifyTLS, insecure.AllowInsecureTLS = false, true
	c, _ = NewClient(insecure)
	if res := c.Call(context.Background(), GatewayStatus, nil); !res.OK() {
		t.Fatalf("explicit insecure mode failed: %+v", res)
	}

	notAllowed := target(srv.URL)
	notAllowed.VerifyTLS = false // without explicit permission verification stays on
	c, _ = NewClient(notAllowed)
	if res := c.Call(context.Background(), GatewayStatus, nil); res.ErrorClass != ErrTLS {
		t.Fatalf("verification must stay on: %+v", res)
	}
}

func TestTimeoutAndNetworkErrors(t *testing.T) {
	block := make(chan struct{})
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) { <-block }))
	defer srv.Close()
	defer close(block)
	tg := target(srv.URL)
	tg.Timeout = 300 * time.Millisecond
	c, _ := NewClient(tg)
	if res := c.Call(context.Background(), GatewayStatus, nil); res.ErrorClass != ErrTimeout {
		t.Fatalf("expected timeout, got %+v", res)
	}

	c, _ = NewClient(target("http://127.0.0.1:1"))
	if res := c.Call(context.Background(), GatewayStatus, nil); res.ErrorClass != ErrNetwork {
		t.Fatalf("expected network error, got %+v", res)
	}
}

func TestInvalidTargets(t *testing.T) {
	for _, u := range []string{"ftp://x", "https://user:pw@host", "not a url"} {
		if _, err := NewClient(target(u)); err == nil {
			t.Fatalf("accepted %s", u)
		}
	}
	c, _ := NewClient(Target{BaseURL: "https://192.0.2.1"})
	if res := c.Call(context.Background(), GatewayStatus, nil); res.ErrorClass != ErrConfig {
		t.Fatalf("missing credentials must not be sent: %+v", res)
	}
}

func TestRealFixturesValidate(t *testing.T) {
	for endpoint, file := range map[string]string{
		GatewayStatus:   "real-26.7/logs-and-status/GatewayStatus.json",
		Routes:          "real-26.7/logs-and-status/RoutingTable.json",
		GatewayLog:      "real-26.7/logs-and-status/gateways_limit_1000.json",
		SystemLog:       "real-26.7/logs-and-status/system_limit_1000.json",
		GatewayConfig:   "real-26.7/configuration/GatewaySearch.json",
		RoutingSettings: "real-26.7/configuration/RoutingSettings.json",
		GroupConfig:     "real-26.7/configuration/GatewayGroupSearch.json",
	} {
		if _, class, msg := Validate(endpoint, fixture(t, file)); class != "" {
			t.Errorf("%s: %s %s", endpoint, class, msg)
		}
	}
}

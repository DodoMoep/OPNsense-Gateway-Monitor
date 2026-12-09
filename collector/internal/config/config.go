// Package config holds the collector's runtime settings (environment) and the central
// configuration delivered by the server.
package config

import (
	"errors"
	"fmt"
	"net/url"
	"os"
	"strings"
	"time"
)

// Runtime are local settings from the environment. Every secret can be supplied as
// VAR_FILE (Docker secret) instead of VAR.
type Runtime struct {
	ServerURL         string
	RegistrationToken string
	ServerCAFile      string
	DataDir           string
	EncryptionKey     string
	EncryptionKeyFile string
	LogLevel          string
	HTTPTimeout       time.Duration
	MinFreeDiskBytes  int64
	InsecureServerTLS bool // only for local development; never documented for production
}

// FromEnv reads the runtime configuration.
func FromEnv(getenv func(string) string) (Runtime, error) {
	readSecret := func(name string) (string, error) {
		if file := getenv(name + "_FILE"); file != "" {
			b, err := os.ReadFile(file)
			if err != nil {
				return "", fmt.Errorf("read %s_FILE: %w", name, err)
			}
			return strings.TrimSpace(string(b)), nil
		}
		return strings.TrimSpace(getenv(name)), nil
	}
	token, err := readSecret("COLLECTOR_TOKEN")
	if err != nil {
		return Runtime{}, err
	}
	r := Runtime{
		ServerURL:         strings.TrimRight(strings.TrimSpace(getenv("SERVER_URL")), "/"),
		RegistrationToken: token,
		ServerCAFile:      getenv("SERVER_CA_FILE"),
		DataDir:           or(getenv("DATA_DIR"), "/data"),
		EncryptionKey:     getenv("COLLECTOR_ENCRYPTION_KEY"),
		EncryptionKeyFile: getenv("COLLECTOR_ENCRYPTION_KEY_FILE"),
		LogLevel:          or(getenv("LOG_LEVEL"), "info"),
		HTTPTimeout:       30 * time.Second,
		MinFreeDiskBytes:  100 << 20,
		InsecureServerTLS: getenv("OGM_DEV_INSECURE_SERVER_TLS") == "1",
	}
	if r.ServerURL == "" {
		return r, errors.New("SERVER_URL is required")
	}
	u, err := url.Parse(r.ServerURL)
	if err != nil || u.Host == "" || (u.Scheme != "https" && u.Scheme != "http") {
		return r, errors.New("SERVER_URL must be an absolute http(s) URL")
	}
	return r, nil
}

func or(v, def string) string {
	if v == "" {
		return def
	}
	return v
}

// Central is the configuration delivered by GET /api/v1/collector/configuration.
type Central struct {
	Version             int        `json:"version"`
	ProtocolVersion     int        `json:"protocol_version"`
	HeartbeatInterval   int        `json:"heartbeat_interval"`
	ConfigCheckInterval int        `json:"config_check_interval"`
	Buffer              Buffer     `json:"buffer"`
	Sync                Sync       `json:"sync"`
	Logs                Logs       `json:"logs"`
	Firewalls           []Firewall `json:"firewalls"`
}

// Buffer limits.
type Buffer struct {
	MaxDays int `json:"max_days"`
	MaxMB   int `json:"max_mb"`
}

// Sync settings.
type Sync struct {
	BatchSize   int    `json:"batch_size"`
	Parallelism int    `json:"parallelism"`
	Compression string `json:"compression"`
}

// Stream is one log stream (log type + search phrase).
type Stream struct {
	LogType      string `json:"log_type"`
	SearchPhrase string `json:"search_phrase"`
}

// Logs import settings.
type Logs struct {
	Streams             []Stream `json:"streams"`
	PageSize            int      `json:"page_size"`
	OverlapSeconds      int      `json:"overlap_seconds"`
	MaxPagesIncremental int      `json:"max_pages_incremental"`
	MaxPagesInitial     int      `json:"max_pages_initial"`
	InitialLookbackDays int      `json:"initial_lookback_days"`
}

// Reimport is a manual historical import request.
type Reimport struct {
	ID        string `json:"id"`
	FromLocal string `json:"from_local"`
}

// Firewall to monitor.
type Firewall struct {
	ID               int64          `json:"id"`
	Name             string         `json:"name"`
	BaseURL          string         `json:"base_url"`
	APIKey           string         `json:"api_key"`
	APISecret        string         `json:"api_secret"`
	VerifyTLS        bool           `json:"verify_tls"`
	AllowInsecureTLS bool           `json:"allow_insecure_tls"`
	CACertificate    string         `json:"ca_certificate"`
	TimeoutSeconds   int            `json:"timeout_seconds"`
	Timezone         string         `json:"timezone"`
	Intervals        map[string]int `json:"intervals"`
	Functions        []string       `json:"functions"`
	Maintenance      bool           `json:"maintenance"`
	Reimport         *Reimport      `json:"reimport"`
}

// Interval returns the configured interval for an endpoint with sane bounds.
func (f Firewall) Interval(endpoint string, def int) time.Duration {
	v := f.Intervals[endpoint]
	if v <= 0 {
		v = def
	}
	if v < 10 {
		v = 10
	}
	return time.Duration(v) * time.Second
}

// Defaults fills missing values.
func (c *Central) Defaults() {
	if c.HeartbeatInterval <= 0 {
		c.HeartbeatInterval = 30
	}
	if c.ConfigCheckInterval <= 0 {
		c.ConfigCheckInterval = 60
	}
	if c.Buffer.MaxDays <= 0 {
		c.Buffer.MaxDays = 30
	}
	if c.Buffer.MaxMB <= 0 {
		c.Buffer.MaxMB = 2048
	}
	if c.Sync.BatchSize <= 0 {
		c.Sync.BatchSize = 500
	}
	if c.Sync.Parallelism <= 0 {
		c.Sync.Parallelism = 1
	}
	if c.Logs.PageSize <= 0 {
		c.Logs.PageSize = 500
	}
	if c.Logs.OverlapSeconds <= 0 {
		c.Logs.OverlapSeconds = 4500
	}
	if c.Logs.MaxPagesIncremental <= 0 {
		c.Logs.MaxPagesIncremental = 20
	}
	if c.Logs.MaxPagesInitial <= 0 {
		c.Logs.MaxPagesInitial = 200
	}
	if c.Logs.InitialLookbackDays <= 0 {
		c.Logs.InitialLookbackDays = 30
	}
	if len(c.Logs.Streams) == 0 {
		c.Logs.Streams = []Stream{{"gateways", "ALERT"}, {"gateways", "MONITOR"}, {"system", "ROUTING:"}}
	}
}

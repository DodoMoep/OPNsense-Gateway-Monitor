package config

import (
	"os"
	"path/filepath"
	"testing"
	"time"
)

func TestFromEnvWithSecretFile(t *testing.T) {
	dir := t.TempDir()
	tokenFile := filepath.Join(dir, "token")
	_ = os.WriteFile(tokenFile, []byte("ogmc_reg_abc\n"), 0o600)
	env := map[string]string{"SERVER_URL": "https://monitor.example.com/", "COLLECTOR_TOKEN_FILE": tokenFile}
	rt, err := FromEnv(func(k string) string { return env[k] })
	if err != nil {
		t.Fatal(err)
	}
	if rt.ServerURL != "https://monitor.example.com" || rt.RegistrationToken != "ogmc_reg_abc" || rt.DataDir != "/data" {
		t.Fatalf("%+v", rt)
	}
	for _, bad := range []string{"", "ftp://x", "monitor.example.com"} {
		env["SERVER_URL"] = bad
		if _, err := FromEnv(func(k string) string { return env[k] }); err == nil {
			t.Fatalf("accepted %q", bad)
		}
	}
}

func TestDefaultsAndIntervals(t *testing.T) {
	c := Central{}
	c.Defaults()
	if c.HeartbeatInterval != 30 || c.Buffer.MaxDays != 30 || c.Logs.OverlapSeconds != 4500 || len(c.Logs.Streams) != 3 {
		t.Fatalf("%+v", c)
	}
	fw := Firewall{Intervals: map[string]int{"gateway_status": 5, "routes": 45}}
	if fw.Interval("gateway_status", 30) != 10*time.Second {
		t.Fatal("lower bound")
	}
	if fw.Interval("routes", 30) != 45*time.Second || fw.Interval("gateway_log", 60) != time.Minute {
		t.Fatal("interval")
	}
}

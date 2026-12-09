// Command ogm-collector is the decentral collector of OPNsense Gateway Monitor.
//
//	ogm-collector [run]                 start collecting (default)
//	ogm-collector backup <file>         consistent SQLite backup (VACUUM INTO)
//	ogm-collector backup --prune <dir>  keep the 7 newest backups in dir
//	ogm-collector healthcheck           container health probe
//	ogm-collector version
package main

import (
	"context"
	"fmt"
	"log/slog"
	"os"
	"os/signal"
	"path/filepath"
	"sort"
	"strings"
	"syscall"
	"time"
	_ "time/tzdata" // firewall time zones without OS tzdata (distroless image)

	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/agent"
	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/config"
	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/secrets"
	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/server"
	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/store"
)

// version is set at build time: -ldflags "-X main.version=1.0.0".
var version = "dev"

func main() {
	cmd := "run"
	if len(os.Args) > 1 {
		cmd = os.Args[1]
	}
	switch cmd {
	case "run":
		os.Exit(run())
	case "backup":
		os.Exit(backup(os.Args[2:]))
	case "healthcheck":
		dataDir := os.Getenv("DATA_DIR")
		if dataDir == "" {
			dataDir = "/data"
		}
		status, ok := agent.CheckHealthFile(filepath.Join(dataDir, "health.json"), 3*time.Minute)
		fmt.Println(status)
		if !ok {
			os.Exit(1)
		}
	case "version":
		fmt.Println(version)
	default:
		fmt.Fprintf(os.Stderr, "unknown command %q\n", cmd)
		os.Exit(2)
	}
}

func newLogger(level string) *slog.Logger {
	var l slog.Level
	switch strings.ToLower(level) {
	case "debug":
		l = slog.LevelDebug
	case "warn", "warning":
		l = slog.LevelWarn
	case "error":
		l = slog.LevelError
	default:
		l = slog.LevelInfo
	}
	return slog.New(slog.NewJSONHandler(os.Stdout, &slog.HandlerOptions{Level: l}))
}

func run() int {
	rt, err := config.FromEnv(os.Getenv)
	log := newLogger(rt.LogLevel)
	if err != nil {
		log.Error("invalid configuration", "error", err.Error())
		return 1
	}
	log = log.With("component", "collector", "version", version)
	if err := os.MkdirAll(rt.DataDir, 0o700); err != nil {
		log.Error("data directory not writable", "error", err.Error())
		return 1
	}

	key, source, err := secrets.LoadKey(rt.EncryptionKey, rt.EncryptionKeyFile, rt.DataDir)
	if err != nil {
		log.Error("encryption key", "error", err.Error())
		return 1
	}
	if source == "generated" {
		log.Warn("using generated data key in the data volume; supply COLLECTOR_ENCRYPTION_KEY_FILE for stronger protection")
	}
	box, err := secrets.NewBox(key)
	if err != nil {
		log.Error("encryption key", "error", err.Error())
		return 1
	}

	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGINT, syscall.SIGTERM)
	defer stop()

	st, err := store.Open(ctx, filepath.Join(rt.DataDir, "collector.db"))
	if err != nil {
		log.Error("opening local buffer failed", "error", err.Error())
		return 1
	}
	defer st.Close()

	srv, err := server.NewClient(rt.ServerURL, rt.ServerCAFile, rt.HTTPTimeout, rt.InsecureServerTLS, version)
	if err != nil {
		log.Error("server client", "error", err.Error())
		return 1
	}

	log.Info("collector starting", "server", rt.ServerURL, "data_dir", rt.DataDir)
	if err := agent.New(rt, st, box, srv, log, version).Run(ctx); err != nil {
		log.Error("collector stopped with error", "error", err.Error())
		return 1
	}
	log.Info("collector stopped")
	return 0
}

func backup(args []string) int {
	dataDir := os.Getenv("DATA_DIR")
	if dataDir == "" {
		dataDir = "/data"
	}
	if len(args) == 2 && args[0] == "--prune" {
		return prune(args[1], 7)
	}
	if len(args) != 1 {
		fmt.Fprintln(os.Stderr, "usage: ogm-collector backup <file> | backup --prune <dir>")
		return 2
	}
	target := args[0]
	if err := os.MkdirAll(filepath.Dir(target), 0o700); err != nil {
		fmt.Fprintln(os.Stderr, err)
		return 1
	}
	ctx := context.Background()
	st, err := store.Open(ctx, filepath.Join(dataDir, "collector.db"))
	if err != nil {
		fmt.Fprintln(os.Stderr, err)
		return 1
	}
	defer st.Close()
	if err := st.Backup(ctx, target); err != nil {
		fmt.Fprintln(os.Stderr, err)
		return 1
	}
	fmt.Println(target)
	return 0
}

func prune(dir string, keep int) int {
	entries, err := filepath.Glob(filepath.Join(dir, "collector-*.db"))
	if err != nil {
		return 1
	}
	sort.Strings(entries)
	for i := 0; i < len(entries)-keep; i++ {
		_ = os.Remove(entries[i])
	}
	return 0
}

package secrets

import (
	"bytes"
	"encoding/base64"
	"os"
	"path/filepath"
	"testing"
)

func TestSealOpenAndPurposeBinding(t *testing.T) {
	box, err := NewBox(bytes.Repeat([]byte{1}, 32))
	if err != nil {
		t.Fatal(err)
	}
	sealed, err := box.Seal([]byte("token"), "identity")
	if err != nil {
		t.Fatal(err)
	}
	if bytes.Contains(sealed, []byte("token")) {
		t.Fatal("plaintext visible")
	}
	if out, err := box.Open(sealed, "identity"); err != nil || string(out) != "token" {
		t.Fatalf("open: %v %q", err, out)
	}
	if _, err := box.Open(sealed, "config"); err == nil {
		t.Fatal("purpose not bound")
	}
	if _, err := NewBox([]byte("short")); err == nil {
		t.Fatal("short key accepted")
	}
}

func TestLoadKeySources(t *testing.T) {
	dir := t.TempDir()
	k, src, err := LoadKey("", "", dir)
	if err != nil || len(k) != 32 || src != "generated" {
		t.Fatalf("generate: %v %s", err, src)
	}
	info, err := os.Stat(filepath.Join(dir, "keys", "data.key"))
	if err != nil {
		t.Fatal(err)
	}
	perm := info.Mode().Perm()
	if os.PathSeparator == '/' && perm != 0o600 {
		t.Fatalf("key file permissions: %v", perm)
	}
	again, _, _ := LoadKey("", "", dir)
	if !bytes.Equal(k, again) {
		t.Fatal("generated key not persisted")
	}

	explicit := base64.StdEncoding.EncodeToString(bytes.Repeat([]byte{9}, 32))
	if k, src, err := LoadKey(explicit, "", dir); err != nil || src != "env" || k[0] != 9 {
		t.Fatalf("env key: %v", err)
	}
	file := filepath.Join(dir, "secret")
	_ = os.WriteFile(file, []byte(explicit+"\n"), 0o600)
	if _, src, err := LoadKey("", file, dir); err != nil || src != "file" {
		t.Fatalf("file key: %v", err)
	}
	if _, _, err := LoadKey("not-a-key", "", dir); err == nil {
		t.Fatal("invalid key accepted")
	}
}

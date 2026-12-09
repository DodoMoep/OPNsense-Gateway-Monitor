// Package secrets provides AES-256-GCM sealing of locally stored secrets (ADR-0007).
package secrets

import (
	"crypto/aes"
	"crypto/cipher"
	"crypto/rand"
	"encoding/base64"
	"encoding/hex"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
)

// Box seals and opens data with a 32-byte key.
type Box struct{ aead cipher.AEAD }

// NewBox creates a box from a raw 32-byte key.
func NewBox(key []byte) (*Box, error) {
	if len(key) != 32 {
		return nil, fmt.Errorf("encryption key must be 32 bytes, got %d", len(key))
	}
	block, err := aes.NewCipher(key)
	if err != nil {
		return nil, err
	}
	aead, err := cipher.NewGCM(block)
	if err != nil {
		return nil, err
	}
	return &Box{aead: aead}, nil
}

// Seal encrypts plaintext with additional data binding it to a purpose (e.g. "identity").
func (b *Box) Seal(plaintext []byte, purpose string) ([]byte, error) {
	nonce := make([]byte, b.aead.NonceSize())
	if _, err := rand.Read(nonce); err != nil {
		return nil, err
	}
	return append(nonce, b.aead.Seal(nil, nonce, plaintext, []byte(purpose))...), nil
}

// Open decrypts data sealed with the same purpose.
func (b *Box) Open(sealed []byte, purpose string) ([]byte, error) {
	n := b.aead.NonceSize()
	if len(sealed) < n {
		return nil, errors.New("ciphertext too short")
	}
	return b.aead.Open(nil, sealed[:n], sealed[n:], []byte(purpose))
}

// LoadKey resolves the data key: explicit base64 value, key file (Docker secret), or a
// generated key file inside the data directory (mode 0600).
func LoadKey(value, file, dataDir string) ([]byte, string, error) {
	decode := func(s string) ([]byte, error) {
		s = strings.TrimSpace(s)
		if k, err := base64.StdEncoding.DecodeString(s); err == nil && len(k) == 32 {
			return k, nil
		}
		if k, err := hex.DecodeString(s); err == nil && len(k) == 32 {
			return k, nil
		}
		return nil, errors.New("key must be 32 bytes base64 (openssl rand -base64 32)")
	}
	if value != "" {
		k, err := decode(value)
		return k, "env", err
	}
	if file != "" {
		raw, err := os.ReadFile(file)
		if err != nil {
			return nil, "", fmt.Errorf("read key file: %w", err)
		}
		k, err := decode(string(raw))
		return k, "file", err
	}
	path := filepath.Join(dataDir, "keys", "data.key")
	if raw, err := os.ReadFile(path); err == nil {
		k, err := decode(string(raw))
		return k, "generated", err
	}
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return nil, "", err
	}
	key := make([]byte, 32)
	if _, err := rand.Read(key); err != nil {
		return nil, "", err
	}
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, []byte(base64.StdEncoding.EncodeToString(key)+"\n"), 0o600); err != nil {
		return nil, "", err
	}
	if err := os.Rename(tmp, path); err != nil {
		return nil, "", err
	}
	return key, "generated", nil
}

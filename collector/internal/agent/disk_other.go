//go:build !linux

package agent

// FreeDisk is not implemented on this platform (the container runs on Linux).
func FreeDisk(string) (int64, bool) { return 0, false }

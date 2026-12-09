//go:build linux

package agent

import "syscall"

// FreeDisk returns free bytes available to unprivileged users on the filesystem of path.
func FreeDisk(path string) (int64, bool) {
	var st syscall.Statfs_t
	if err := syscall.Statfs(path, &st); err != nil {
		return 0, false
	}
	return int64(st.Bavail) * int64(st.Bsize), true
}

//go:build !windows

package agent

import (
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"syscall"
)

// findTrustedExecutable prefers fixed system paths, then falls back to PATH
// only if the resolved binary and its parent directory are not writable by
// other local users and the owner is root or the current service user.
func findTrustedExecutable(name string, fixed ...string) (string, error) {
	for _, candidate := range fixed {
		if isTrustedExecutable(candidate) {
			return candidate, nil
		}
	}
	path, err := exec.LookPath(name)
	if err != nil {
		return "", err
	}
	resolved, err := filepath.EvalSymlinks(path)
	if err != nil {
		return "", err
	}
	if !isTrustedExecutable(resolved) {
		return "", errors.New(name + " resolves to an untrusted path")
	}
	return resolved, nil
}

func isTrustedExecutable(path string) bool {
	info, err := os.Stat(path)
	if err != nil || !info.Mode().IsRegular() || info.Mode().Perm()&0o111 == 0 || info.Mode().Perm()&0o022 != 0 {
		return false
	}
	if stat, ok := info.Sys().(*syscall.Stat_t); ok {
		if stat.Uid != 0 && stat.Uid != uint32(os.Geteuid()) {
			return false
		}
	}
	parent, err := os.Stat(filepath.Dir(path))
	if err != nil || !parent.IsDir() || parent.Mode().Perm()&0o022 != 0 {
		return false
	}
	return true
}

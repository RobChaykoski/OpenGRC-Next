//go:build !windows

package agent

import (
	"errors"
	"os"
	"path/filepath"
	"runtime"
	"strings"
)

func runtimeOS() string { return runtime.GOOS }

func runtimeArch() string { return runtime.GOARCH }

func validateServerURL(serverURL string) error {
	if strings.TrimSpace(serverURL) == "" {
		return errors.New("server_url is required")
	}
	lower := strings.ToLower(serverURL)
	if !strings.HasPrefix(lower, "https://") {
		if !strings.HasPrefix(lower, "http://127.0.0.1") && !strings.HasPrefix(lower, "http://localhost") && !strings.HasPrefix(lower, "http://[::1]") {
			return errors.New("server_url must use https (loopback http is allowed for tests)")
		}
	}
	return nil
}

func writeSecureFile(path string, data []byte) error {
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return err
	}
	tmp, err := os.CreateTemp(filepath.Dir(path), ".agent-cred-*")
	if err != nil {
		return err
	}
	tmpName := tmp.Name()
	defer os.Remove(tmpName)
	if err := tmp.Chmod(0o600); err != nil {
		_ = tmp.Close()
		return err
	}
	if _, err := tmp.Write(data); err != nil {
		_ = tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	if err := os.Rename(tmpName, path); err != nil {
		return err
	}
	return os.Chmod(path, 0o600)
}

func readSecureFile(path string) ([]byte, error) {
	info, err := os.Stat(path)
	if err != nil {
		return nil, err
	}
	if info.Mode().Perm()&0o077 != 0 {
		return nil, errors.New("credentials file must not be readable by group or others (chmod 600)")
	}
	return os.ReadFile(path)
}

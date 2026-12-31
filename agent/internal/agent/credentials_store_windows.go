//go:build windows

package agent

import (
	"bytes"
	"encoding/base64"
	"errors"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"syscall"
	"unsafe"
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

type dataBlob struct {
	cbData uint32
	pbData *byte
}

var (
	crypt32                = syscall.NewLazyDLL("crypt32.dll")
	kernel32               = syscall.NewLazyDLL("kernel32.dll")
	procCryptProtectData   = crypt32.NewProc("CryptProtectData")
	procCryptUnprotectData = crypt32.NewProc("CryptUnprotectData")
	procLocalFree          = kernel32.NewProc("LocalFree")
)

func dpapiProtect(data []byte) ([]byte, error) {
	if len(data) == 0 {
		return nil, errors.New("empty data")
	}
	in := dataBlob{cbData: uint32(len(data)), pbData: &data[0]}
	var out dataBlob
	r, _, callErr := procCryptProtectData.Call(
		uintptr(unsafe.Pointer(&in)),
		0,
		0,
		0,
		0,
		uintptr(0x01),
		uintptr(unsafe.Pointer(&out)),
	)
	if r == 0 {
		return nil, callErr
	}
	defer procLocalFree.Call(uintptr(unsafe.Pointer(out.pbData)))
	result := make([]byte, out.cbData)
	copy(result, unsafe.Slice(out.pbData, out.cbData))
	return result, nil
}

func dpapiUnprotect(data []byte) ([]byte, error) {
	if len(data) == 0 {
		return nil, errors.New("empty data")
	}
	in := dataBlob{cbData: uint32(len(data)), pbData: &data[0]}
	var out dataBlob
	r, _, callErr := procCryptUnprotectData.Call(
		uintptr(unsafe.Pointer(&in)),
		0,
		0,
		0,
		0,
		uintptr(0x01),
		uintptr(unsafe.Pointer(&out)),
	)
	if r == 0 {
		return nil, callErr
	}
	defer procLocalFree.Call(uintptr(unsafe.Pointer(out.pbData)))
	result := make([]byte, out.cbData)
	copy(result, unsafe.Slice(out.pbData, out.cbData))
	return result, nil
}

func writeSecureFile(path string, data []byte) error {
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return err
	}
	protected, err := dpapiProtect(data)
	if err != nil {
		return err
	}
	encoded := append([]byte("dpapi1:"), []byte(base64.StdEncoding.EncodeToString(protected))...)
	tmp, err := os.CreateTemp(filepath.Dir(path), ".agent-cred-*")
	if err != nil {
		return err
	}
	tmpName := tmp.Name()
	defer os.Remove(tmpName)
	if _, err := tmp.Write(encoded); err != nil {
		_ = tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	if err := os.Rename(tmpName, path); err != nil {
		return err
	}
	return nil
}

func readSecureFile(path string) ([]byte, error) {
	raw, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}
	if !bytes.HasPrefix(raw, []byte("dpapi1:")) {
		return nil, errors.New("credentials file is not DPAPI protected")
	}
	decoded, err := base64.StdEncoding.DecodeString(strings.TrimSpace(string(raw[len("dpapi1:"):])))
	if err != nil {
		return nil, errors.New("credentials file is malformed")
	}
	return dpapiUnprotect(decoded)
}

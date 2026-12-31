//go:build !windows

package agent

import (
	"os"
	"path/filepath"
	"testing"
)

func TestFindTrustedExecutableRejectsWritablePaths(t *testing.T) {
	dir := t.TempDir()
	tool := filepath.Join(dir, "tool")
	if err := os.WriteFile(tool, []byte("#!/bin/sh\n"), 0o755); err != nil {
		t.Fatal(err)
	}
	if got, err := findTrustedExecutable("nonexistent-opengrc-tool", tool); err != nil || got != tool {
		t.Fatalf("trusted temp tool rejected: got=%q err=%v", got, err)
	}
	if err := os.Chmod(tool, 0o777); err != nil {
		t.Fatal(err)
	}
	if _, err := findTrustedExecutable("nonexistent-opengrc-tool", tool); err == nil {
		t.Fatal("group/world-writable tool was accepted")
	}
	if err := os.Chmod(tool, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(dir, 0o777); err != nil {
		t.Fatal(err)
	}
	if _, err := findTrustedExecutable("nonexistent-opengrc-tool", tool); err == nil {
		t.Fatal("tool in group/world-writable directory was accepted")
	}
}

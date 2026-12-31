//go:build linux

package agent

import (
	"context"
	"strings"
	"testing"
)

func TestLinuxApplyFailsClosedWithoutRunningUnsupportedOrInvalidJobs(t *testing.T) {
	result, err := applyUpdateJob(context.Background(), UpdateJob{Kind: "winget", Identifiers: []string{"7zip.7zip"}})
	if err == nil || result.Success || strings.Join(result.Failed, ",") != "7zip.7zip" {
		t.Fatalf("unsupported kind result=%+v err=%v", result, err)
	}
	result, err = applyUpdateJob(context.Background(), UpdateJob{Kind: "apt", Identifiers: []string{"-y"}})
	if err == nil || result.Success || strings.Join(result.Failed, ",") != "-y" {
		t.Fatalf("invalid identifier result=%+v err=%v", result, err)
	}
}

func TestLinuxAptFailsClosedWhenAptGetIsUnavailable(t *testing.T) {
	t.Setenv("PATH", t.TempDir())
	result, err := applyUpdateJob(context.Background(), UpdateJob{Kind: "apt", Identifiers: []string{"openssl"}})
	if err == nil || result.Success || result.Error != "apt-get is not available at a trusted path" || strings.Join(result.Failed, ",") != "openssl" {
		t.Fatalf("missing apt-get result=%+v err=%v", result, err)
	}
}

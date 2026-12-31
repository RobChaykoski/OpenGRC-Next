//go:build darwin

package agent

import (
	"context"
	"strings"
	"testing"
)

func TestDarwinApplyFailsClosedWithoutRunningUnsupportedOrInvalidJobs(t *testing.T) {
	result, err := applyUpdateJob(context.Background(), UpdateJob{Kind: "apt", Identifiers: []string{"openssl"}})
	if err == nil || result.Success || strings.Join(result.Failed, ",") != "openssl" {
		t.Fatalf("unsupported kind result=%+v err=%v", result, err)
	}
	result, err = applyUpdateJob(context.Background(), UpdateJob{Kind: "softwareupdate", Identifiers: []string{"-i"}})
	if err == nil || result.Success || strings.Join(result.Failed, ",") != "-i" {
		t.Fatalf("invalid identifier result=%+v err=%v", result, err)
	}
}

//go:build !windows && !linux && !darwin

package agent

import "context"

func collectOSVersion(ctx context.Context) string { return "" }

func collectSoftware(ctx context.Context) ([]SoftwareItem, string, []string) {
	return nil, "error", []string{ErrUnsupportedOS.Error()}
}

func collectPatchUpdates(ctx context.Context) (PatchUpdates, []string) {
	return PatchUpdates{}, []string{ErrUnsupportedOS.Error()}
}

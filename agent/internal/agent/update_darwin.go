//go:build darwin

package agent

import (
	"context"
	"errors"
	"fmt"
	"os"
	"os/exec"
)

func applyUpdateJob(ctx context.Context, job UpdateJob) (UpdateJobResult, error) {
	if err := validateUpdateJob(job); err != nil {
		return failedUpdateResult(job.Identifiers, err.Error()), err
	}
	switch job.Kind {
	case "brew":
		path, err := findBrew()
		if err != nil {
			message := "brew is not available"
			return failedUpdateResult(job.Identifiers, message), errors.New(message)
		}
		return applyUpdateIdentifiers(ctx, path, "brew", "brew", job.Identifiers, []string{
			"HOMEBREW_NO_AUTO_UPDATE=1",
			"HOMEBREW_NO_INSTALL_CLEANUP=1",
		}), nil
	case "softwareupdate":
		path, err := findSoftwareUpdate()
		if err != nil {
			message := "softwareupdate is not available"
			return failedUpdateResult(job.Identifiers, message), errors.New(message)
		}
		return applyUpdateIdentifiers(ctx, path, "softwareupdate", "softwareupdate", job.Identifiers, nil), nil
	default:
		err := fmt.Errorf("update job kind %q is not supported on darwin", job.Kind)
		return failedUpdateResult(job.Identifiers, err.Error()), err
	}
}

func findBrew() (string, error) {
	if path, err := exec.LookPath("brew"); err == nil {
		return path, nil
	}
	for _, candidate := range []string{"/opt/homebrew/bin/brew", "/usr/local/bin/brew"} {
		if info, err := os.Stat(candidate); err == nil && !info.IsDir() {
			return candidate, nil
		}
	}
	return "", errors.New("brew not found")
}

func findSoftwareUpdate() (string, error) {
	if path, err := exec.LookPath("softwareupdate"); err == nil {
		return path, nil
	}
	if info, err := os.Stat("/usr/sbin/softwareupdate"); err == nil && !info.IsDir() {
		return "/usr/sbin/softwareupdate", nil
	}
	return "", errors.New("softwareupdate not found")
}

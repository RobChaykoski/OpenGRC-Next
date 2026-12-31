//go:build darwin

package agent

import (
	"context"
	"errors"
	"fmt"
)

func applyUpdateJob(ctx context.Context, job UpdateJob) (UpdateJobResult, error) {
	if err := validateUpdateJob(job); err != nil {
		return failedUpdateResult(job.Identifiers, err.Error()), err
	}
	switch job.Kind {
	case "brew":
		path, err := findTrustedExecutable("brew", "/opt/homebrew/bin/brew", "/usr/local/bin/brew")
		if err != nil {
			message := "brew is not available at a trusted path"
			return failedUpdateResult(job.Identifiers, message), errors.New(message)
		}
		return applyUpdateIdentifiers(ctx, path, "brew", "brew", job.Identifiers, []string{
			"HOMEBREW_NO_AUTO_UPDATE=1",
			"HOMEBREW_NO_INSTALL_CLEANUP=1",
		}), nil
	case "softwareupdate":
		path, err := findTrustedExecutable("softwareupdate", "/usr/sbin/softwareupdate")
		if err != nil {
			message := "softwareupdate is not available at a trusted path"
			return failedUpdateResult(job.Identifiers, message), errors.New(message)
		}
		return applyUpdateIdentifiers(ctx, path, "softwareupdate", "softwareupdate", job.Identifiers, nil), nil
	default:
		err := fmt.Errorf("update job kind %q is not supported on darwin", job.Kind)
		return failedUpdateResult(job.Identifiers, err.Error()), err
	}
}

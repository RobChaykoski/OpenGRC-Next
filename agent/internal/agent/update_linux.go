//go:build linux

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
	var (
		result UpdateJobResult
		err    error
	)
	switch job.Kind {
	case "apt":
		result, err = applyLinuxPackageManager(ctx, "apt-get", "apt-get", "apt", []string{"/usr/bin/apt-get", "/bin/apt-get"}, job.Identifiers, []string{"DEBIAN_FRONTEND=noninteractive"})
	case "dnf":
		result, err = applyLinuxPackageManager(ctx, "dnf", "dnf", "dnf", []string{"/usr/bin/dnf", "/bin/dnf"}, job.Identifiers, nil)
	default:
		err := fmt.Errorf("update job kind %q is not supported on linux", job.Kind)
		return failedUpdateResult(job.Identifiers, err.Error()), err
	}
	if err != nil {
		return result, err
	}
	if fileExists("/var/run/reboot-required") || fileExists("/run/reboot-required") {
		result.RebootRequired = true
	}
	return result, nil
}

func applyLinuxPackageManager(ctx context.Context, name, displayName, kind string, fixedPaths []string, identifiers, extraEnv []string) (UpdateJobResult, error) {
	path, err := findTrustedExecutable(name, fixedPaths...)
	if err != nil {
		message := displayName + " is not available at a trusted path"
		return failedUpdateResult(identifiers, message), errors.New(message)
	}
	return applyUpdateIdentifiers(ctx, path, displayName, kind, identifiers, extraEnv), nil
}

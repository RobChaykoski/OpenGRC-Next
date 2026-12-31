//go:build !windows && !linux && !darwin

package agent

import (
	"context"
	"errors"
)

func applyUpdateJob(ctx context.Context, job UpdateJob) (UpdateJobResult, error) {
	err := errors.New("update application is not supported on this operating system")
	return failedUpdateResult(job.Identifiers, err.Error()), err
}

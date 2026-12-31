//go:build !windows

package agent

import (
	"context"
	"errors"
)

func applyUpdateJob(ctx context.Context, job UpdateJob) (UpdateJobResult, error) {
	err := errors.New("update application is only implemented on Windows in this build")
	return UpdateJobResult{
		Success:   false,
		Installed: []string{},
		Failed:    append([]string{}, job.Identifiers...),
		Error:     err.Error(),
	}, err
}

package agent

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"os"
	"os/exec"
	"regexp"
	"strings"
	"time"
)

const (
	maxUpdateJobIdentifiers = 100
	maxUpdateApplyTimeout   = 30 * time.Minute
)

var (
	windowsUpdateIDPattern     = regexp.MustCompile(`^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$`)
	wingetPackagePattern       = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._+-]{0,127}$`)
	aptPackagePattern          = regexp.MustCompile(`^[a-z0-9][a-z0-9+.-]{0,127}$`)
	dnfPackagePattern          = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._+-]{0,127}$`)
	brewFormulaPattern         = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._+@/-]{0,127}$`)
	softwareUpdateLabelPattern = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9 ._+()-]{0,127}$`)
)

var ErrUpdateJobNotClaimable = errors.New("update job is not claimable")

type UpdateJob struct {
	ID                int      `json:"id"`
	Kind              string   `json:"kind"`
	Identifiers       []string `json:"identifiers"`
	Status            string   `json:"status"`
	MaintenanceAfter  *string  `json:"maintenance_after"`
	MaintenanceBefore *string  `json:"maintenance_before"`
	Claimable         bool     `json:"claimable"`
}

type UpdateJobResult struct {
	AssetIdentifier string   `json:"asset_identifier"`
	Success         bool     `json:"success"`
	Installed       []string `json:"installed"`
	Failed          []string `json:"failed"`
	RebootRequired  bool     `json:"reboot_required"`
	Error           string   `json:"error,omitempty"`
}

type UpdateJobOutcome struct {
	JobID   int
	Kind    string
	Claimed bool
	Result  UpdateJobResult
	Error   error
}

type UpdateRunResult struct {
	Considered int
	Claimed    int
	Succeeded  int
	Failed     int
	Outcomes   []UpdateJobOutcome
}

type UpdateJobClient struct {
	BaseURL         string
	Token           string
	AssetIdentifier string
	HTTPClient      *http.Client
}

func NewUpdateJobClient(baseURL, token, assetIdentifier string, timeout time.Duration) *UpdateJobClient {
	return &UpdateJobClient{
		BaseURL:         strings.TrimRight(baseURL, "/"),
		Token:           token,
		AssetIdentifier: assetIdentifier,
		HTTPClient:      &http.Client{Timeout: timeout},
	}
}

func validateUpdateJob(job UpdateJob) error {
	if len(job.Identifiers) == 0 || len(job.Identifiers) > maxUpdateJobIdentifiers {
		return errors.New("update job must contain 1 to 100 identifiers")
	}
	switch job.Kind {
	case "windows_update":
		for _, id := range job.Identifiers {
			if !windowsUpdateIDPattern.MatchString(id) {
				return errors.New("windows_update job contains an invalid update GUID")
			}
		}
	case "winget":
		for _, id := range job.Identifiers {
			if !wingetPackagePattern.MatchString(id) {
				return errors.New("winget job contains an invalid package id")
			}
		}
	case "apt":
		for _, id := range job.Identifiers {
			if !aptPackagePattern.MatchString(id) {
				return errors.New("apt job contains an invalid package name")
			}
		}
	case "dnf":
		for _, id := range job.Identifiers {
			if !dnfPackagePattern.MatchString(id) {
				return errors.New("dnf job contains an invalid package name")
			}
		}
	case "brew":
		for _, id := range job.Identifiers {
			if !brewFormulaPattern.MatchString(id) {
				return errors.New("brew job contains an invalid formula name")
			}
		}
	case "softwareupdate":
		for _, id := range job.Identifiers {
			if !softwareUpdateLabelPattern.MatchString(id) {
				return errors.New("softwareupdate job contains an invalid update label")
			}
		}
	default:
		return fmt.Errorf("unsupported update job kind %q", job.Kind)
	}
	return nil
}

func failedUpdateResult(identifiers []string, message string) UpdateJobResult {
	return UpdateJobResult{
		Success:   false,
		Installed: []string{},
		Failed:    append([]string{}, identifiers...),
		Error:     message,
	}
}

// updateCommandArgs maps a validated structured identifier to a fixed argument
// array. No shell is involved and identifiers are passed as single argv values.
func updateCommandArgs(kind, identifier string) ([]string, error) {
	switch kind {
	case "apt":
		return []string{"install", "--only-upgrade", "-y", "--no-install-recommends", identifier}, nil
	case "dnf":
		return []string{"upgrade", "-y", identifier}, nil
	case "brew":
		return []string{"upgrade", "--formula", identifier}, nil
	case "softwareupdate":
		return []string{"-i", identifier}, nil
	default:
		return nil, fmt.Errorf("no command mapping for update kind %q", kind)
	}
}

func applyUpdateIdentifiers(ctx context.Context, toolPath, displayName, kind string, identifiers, extraEnv []string) UpdateJobResult {
	result := UpdateJobResult{Success: true, Installed: []string{}, Failed: []string{}}
	env := append(os.Environ(), extraEnv...)
	for _, id := range identifiers {
		args, err := updateCommandArgs(kind, id)
		if err != nil {
			result.Failed = append(result.Failed, id)
			result.Success = false
			if result.Error == "" {
				result.Error = err.Error()
			}
			continue
		}
		cctx, cancel := context.WithTimeout(ctx, maxUpdateApplyTimeout)
		cmd := exec.CommandContext(cctx, toolPath, args...)
		cmd.Stdout = nil
		cmd.Stderr = nil
		cmd.Env = env
		runErr := cmd.Run()
		cancel()
		if runErr == nil {
			result.Installed = append(result.Installed, id)
			continue
		}
		result.Failed = append(result.Failed, id)
		result.Success = false
		if result.Error == "" {
			result.Error = commandFailureMessage(displayName, runErr)
		}
	}
	if len(result.Failed) > 0 {
		result.Success = false
	}
	return result
}

func commandFailureMessage(tool string, err error) string {
	var exitErr *exec.ExitError
	if errors.As(err, &exitErr) {
		return fmt.Sprintf("%s failed (exit %d)", tool, exitErr.ExitCode())
	}
	if errors.Is(err, context.DeadlineExceeded) {
		return fmt.Sprintf("%s timed out", tool)
	}
	return fmt.Sprintf("%s failed", tool)
}

func fileExists(path string) bool {
	_, err := os.Stat(path)
	return err == nil
}

func (j UpdateJob) IsWindowOpen(now time.Time) bool {
	if j.MaintenanceAfter != nil && *j.MaintenanceAfter != "" {
		t, err := time.Parse(time.RFC3339, *j.MaintenanceAfter)
		if err != nil || now.Before(t) {
			return false
		}
	}
	if j.MaintenanceBefore != nil && *j.MaintenanceBefore != "" {
		t, err := time.Parse(time.RFC3339, *j.MaintenanceBefore)
		if err != nil || now.After(t) {
			return false
		}
	}
	return true
}

func (c *UpdateJobClient) List(ctx context.Context) ([]UpdateJob, error) {
	path := "/api/v1/agent/update-jobs?asset_identifier=" + url.QueryEscape(c.AssetIdentifier)
	var response struct {
		Data []UpdateJob `json:"data"`
	}
	if err := c.do(ctx, http.MethodGet, path, nil, &response); err != nil {
		return nil, err
	}
	if response.Data == nil {
		response.Data = []UpdateJob{}
	}
	return response.Data, nil
}

func (c *UpdateJobClient) Claim(ctx context.Context, jobID int) (UpdateJob, error) {
	var response struct {
		Data UpdateJob `json:"data"`
	}
	body := map[string]string{"asset_identifier": c.AssetIdentifier}
	err := c.do(ctx, http.MethodPost, fmt.Sprintf("/api/v1/agent/update-jobs/%d/claim", jobID), body, &response)
	if err != nil {
		if errors.Is(err, errUpdateJobConflict) {
			return UpdateJob{}, ErrUpdateJobNotClaimable
		}
		return UpdateJob{}, err
	}
	return response.Data, nil
}

func (c *UpdateJobClient) ReportResult(ctx context.Context, jobID int, result UpdateJobResult) error {
	if result.Installed == nil {
		result.Installed = []string{}
	}
	if result.Failed == nil {
		result.Failed = []string{}
	}
	return c.do(ctx, http.MethodPost, fmt.Sprintf("/api/v1/agent/update-jobs/%d/result", jobID), result, nil)
}

var errUpdateJobConflict = errors.New("update job conflict")

func (c *UpdateJobClient) do(ctx context.Context, method, path string, payload any, out any) error {
	var body io.Reader
	if payload != nil {
		raw, err := json.Marshal(payload)
		if err != nil {
			return fmt.Errorf("encode update job request: %w", err)
		}
		body = bytes.NewReader(raw)
	}
	req, err := http.NewRequestWithContext(ctx, method, c.BaseURL+path, body)
	if err != nil {
		return err
	}
	req.Header.Set("Authorization", "Bearer "+c.Token)
	req.Header.Set("Accept", "application/json")
	if payload != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	resp, err := c.HTTPClient.Do(req)
	if err != nil {
		return fmt.Errorf("update job request: %w", err)
	}
	defer resp.Body.Close()
	respBody, err := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	if err != nil {
		return fmt.Errorf("read update job response: %w", err)
	}
	if resp.StatusCode == http.StatusConflict {
		return errUpdateJobConflict
	}
	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		message := strings.TrimSpace(string(respBody))
		if len(message) > 300 {
			message = message[:300]
		}
		return fmt.Errorf("update job request failed (HTTP %d): %s", resp.StatusCode, message)
	}
	if out != nil && len(bytes.TrimSpace(respBody)) > 0 {
		if err := json.Unmarshal(respBody, out); err != nil {
			return fmt.Errorf("parse update job response: %w", err)
		}
	}
	return nil
}

// ProcessUpdateJobs polls approved jobs, claims them one at a time, applies the
// structured operation and reports a metadata-only result. It never reboots.
func ProcessUpdateJobs(ctx context.Context, cfg Config) (UpdateRunResult, error) {
	return processUpdateJobs(ctx, cfg, applyUpdateJob)
}

func processUpdateJobs(ctx context.Context, cfg Config, apply func(context.Context, UpdateJob) (UpdateJobResult, error)) (UpdateRunResult, error) {
	result := UpdateRunResult{Outcomes: []UpdateJobOutcome{}}
	if err := cfg.ValidateForPush(); err != nil {
		return result, err
	}
	client := NewUpdateJobClient(cfg.ServerURL, cfg.Token, cfg.AssetIdentifier, cfg.Timeout())
	jobs, err := client.List(ctx)
	if err != nil {
		return result, err
	}

	for _, job := range jobs {
		result.Considered++
		outcome := UpdateJobOutcome{JobID: job.ID, Kind: job.Kind}
		if !job.Claimable || !job.IsWindowOpen(time.Now().UTC()) {
			continue
		}
		if err := validateUpdateJob(job); err != nil {
			outcome.Error = err
			result.Outcomes = append(result.Outcomes, outcome)
			continue
		}
		claimed, err := client.Claim(ctx, job.ID)
		if err != nil {
			if errors.Is(err, ErrUpdateJobNotClaimable) {
				continue
			}
			outcome.Error = err
			result.Outcomes = append(result.Outcomes, outcome)
			continue
		}
		outcome.Claimed = true
		result.Claimed++
		if len(claimed.Identifiers) > 0 {
			job.Identifiers = claimed.Identifiers
		}
		if !job.IsWindowOpen(time.Now().UTC()) {
			outcome.Error = errors.New("maintenance window closed before apply")
			result.Outcomes = append(result.Outcomes, outcome)
			continue
		}

		jobResult, applyErr := apply(ctx, job)
		jobResult.AssetIdentifier = cfg.AssetIdentifier
		if jobResult.Installed == nil {
			jobResult.Installed = []string{}
		}
		if jobResult.Failed == nil {
			jobResult.Failed = []string{}
		}
		if applyErr != nil {
			jobResult.Success = false
			if jobResult.Error == "" {
				jobResult.Error = applyErr.Error()
			}
			outcome.Error = applyErr
		}
		if jobResult.Success {
			result.Succeeded++
		} else {
			result.Failed++
		}
		outcome.Result = jobResult
		if reportErr := reportUpdateResultWithRetry(ctx, client, job.ID, jobResult); reportErr != nil {
			if outcome.Error == nil {
				outcome.Error = reportErr
			} else {
				outcome.Error = fmt.Errorf("%v; report result: %w", outcome.Error, reportErr)
			}
		}
		result.Outcomes = append(result.Outcomes, outcome)
	}

	return result, nil
}

func reportUpdateResultWithRetry(ctx context.Context, client *UpdateJobClient, jobID int, result UpdateJobResult) error {
	var lastErr error
	for attempt := 0; attempt < 3; attempt++ {
		if attempt > 0 {
			select {
			case <-ctx.Done():
				return ctx.Err()
			case <-time.After(time.Duration(attempt) * 200 * time.Millisecond):
			}
		}
		if err := client.ReportResult(ctx, jobID, result); err == nil {
			return nil
		} else {
			lastErr = err
		}
	}
	return lastErr
}

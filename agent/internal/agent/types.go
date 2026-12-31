package agent

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"os"
	"os/exec"
	"runtime"
	"strings"
	"time"
)

const (
	SchemaSoftwareInventory   = "opengrc.software-inventory/v1"
	SchemaEndpointCompliance  = "opengrc.endpoint-compliance/v1"
	SchemaEndpointPatchStatus = "opengrc.endpoint-patch-status/v1"
	SchemaPolicyBundle        = "opengrc.policy-bundle/v1"
)

type SoftwareItem struct {
	Name      string `json:"name"`
	Version   string `json:"version,omitempty"`
	Publisher string `json:"publisher,omitempty"`
	Source    string `json:"source,omitempty"`
}

type PendingUpdate struct {
	ID       string `json:"id"`
	Title    string `json:"title"`
	Severity string `json:"severity"`
}

type HostInfo struct {
	Hostname  string `json:"hostname"`
	OS        string `json:"os"`
	OSVersion string `json:"osVersion"`
	Arch      string `json:"arch"`
}

type InventoryData struct {
	CollectionStatus string         `json:"collectionStatus"`
	SoftwareCount    int            `json:"softwareCount"`
	Truncated        bool           `json:"truncated"`
	Software         []SoftwareItem `json:"software"`
}

type SoftwareInventory struct {
	Schema      string        `json:"schema"`
	GeneratedAt string        `json:"generatedAt"`
	Verdict     string        `json:"verdict"`
	Host        HostInfo      `json:"host"`
	Inventory   InventoryData `json:"inventory"`
	Errors      []string      `json:"errors"`
}

type PatchUpdates struct {
	Total          int             `json:"total"`
	Security       int             `json:"security"`
	Critical       int             `json:"critical"`
	RebootRequired bool            `json:"rebootRequired"`
	Pending        []PendingUpdate `json:"pending"`
}

type PatchStatus struct {
	Schema      string       `json:"schema"`
	GeneratedAt string       `json:"generatedAt"`
	Verdict     string       `json:"verdict"`
	Updates     PatchUpdates `json:"updates"`
	Errors      []string     `json:"errors"`
}

type PolicyCheck struct {
	ID          string `json:"id"`
	Type        string `json:"type"`
	Title       string `json:"title,omitempty"`
	Name        string `json:"name,omitempty"`
	MinVersion  string `json:"min_version,omitempty"`
	MaxVersion  string `json:"max_version,omitempty"`
	Value       string `json:"value,omitempty"`
	Severity    string `json:"severity,omitempty"`
	Description string `json:"description,omitempty"`
}

type Policy struct {
	Version  string        `json:"version"`
	IssuedAt string        `json:"issued_at"`
	Checks   []PolicyCheck `json:"checks"`
}

type CheckResult struct {
	ID       string `json:"id"`
	Title    string `json:"title"`
	Type     string `json:"type"`
	Status   string `json:"status"`
	Expected string `json:"expected,omitempty"`
	Actual   string `json:"actual,omitempty"`
}

type ComplianceChecks struct {
	Total   int           `json:"total"`
	Passed  int           `json:"passed"`
	Failed  int           `json:"failed"`
	Unknown int           `json:"unknown"`
	Results []CheckResult `json:"results"`
}

type ComplianceReport struct {
	Schema        string           `json:"schema"`
	GeneratedAt   string           `json:"generatedAt"`
	PolicyVersion string           `json:"policyVersion"`
	PolicySha256  string           `json:"policySha256"`
	Verdict       string           `json:"verdict"`
	Checks        ComplianceChecks `json:"checks"`
	Errors        []string         `json:"errors"`
}

const maxSoftwareItems = 5000

func nowUTC() string {
	return time.Now().UTC().Format(time.RFC3339)
}

func CollectSoftwareInventory(ctx context.Context) SoftwareInventory {
	hostname, _ := os.Hostname()
	host := HostInfo{
		Hostname:  hostname,
		OS:        runtime.GOOS,
		OSVersion: collectOSVersion(ctx),
		Arch:      runtime.GOARCH,
	}

	items, status, errs := collectSoftware(ctx)
	truncated := false
	if len(items) > maxSoftwareItems {
		items = items[:maxSoftwareItems]
		truncated = true
	}
	if items == nil {
		items = []SoftwareItem{}
	}
	if errs == nil {
		errs = []string{}
	}
	verdict := "passed"
	if status != "ok" || len(items) == 0 {
		verdict = "unknown"
		if status == "ok" {
			status = "partial"
			errs = append(errs, "no software items collected")
		}
	}

	return SoftwareInventory{
		Schema:      SchemaSoftwareInventory,
		GeneratedAt: nowUTC(),
		Verdict:     verdict,
		Host:        host,
		Inventory: InventoryData{
			CollectionStatus: status,
			SoftwareCount:    len(items),
			Truncated:        truncated,
			Software:         items,
		},
		Errors: errs,
	}
}

func CollectPatchStatus(ctx context.Context) PatchStatus {
	updates, errs := collectPatchUpdates(ctx)
	if updates.Pending == nil {
		updates.Pending = []PendingUpdate{}
	}
	if errs == nil {
		errs = []string{}
	}
	updates.Total = len(updates.Pending)
	verdict := "passed"
	if len(errs) > 0 {
		verdict = "unknown"
	} else if updates.Security > 0 || updates.Critical > 0 || updates.RebootRequired {
		verdict = "failed"
	}

	return PatchStatus{
		Schema:      SchemaEndpointPatchStatus,
		GeneratedAt: nowUTC(),
		Verdict:     verdict,
		Updates:     updates,
		Errors:      errs,
	}
}

const maxCommandOutputBytes = 8 << 20

type boundedBuffer struct {
	buf   bytes.Buffer
	limit int
}

func (b *boundedBuffer) Write(p []byte) (int, error) {
	if b.limit > 0 && b.buf.Len()+len(p) > b.limit {
		return 0, errors.New("command output exceeds limit")
	}
	return b.buf.Write(p)
}

func runCommand(ctx context.Context, timeout time.Duration, name string, args ...string) ([]byte, error) {
	cctx, cancel := context.WithTimeout(ctx, timeout)
	defer cancel()
	cmd := exec.CommandContext(cctx, name, args...)
	out := &boundedBuffer{limit: maxCommandOutputBytes}
	cmd.Stdout = out
	err := cmd.Run()
	return out.buf.Bytes(), err
}

func parseJSONList[T any](data []byte) ([]T, error) {
	trimmed := strings.TrimSpace(string(data))
	if trimmed == "" || trimmed == "null" {
		return []T{}, nil
	}
	var list []T
	if err := json.Unmarshal([]byte(trimmed), &list); err == nil {
		return list, nil
	}
	var one T
	if err := json.Unmarshal([]byte(trimmed), &one); err != nil {
		return nil, err
	}
	return []T{one}, nil
}

func cleanString(s string) string {
	return strings.TrimSpace(s)
}

var ErrUnsupportedOS = errors.New("unsupported operating system")

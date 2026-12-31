//go:build darwin

package agent

import (
	"context"
	"encoding/json"
	"fmt"
	"strings"
	"time"
)

func collectOSVersion(ctx context.Context) string {
	path, err := findTrustedExecutable("sw_vers", "/usr/bin/sw_vers")
	if err != nil {
		return ""
	}
	out, err := runCommand(ctx, 15*time.Second, path, "-productVersion")
	if err != nil {
		return ""
	}
	return cleanString(string(out))
}

func collectSoftware(ctx context.Context) ([]SoftwareItem, string, []string) {
	path, err := findTrustedExecutable("system_profiler", "/usr/sbin/system_profiler")
	if err != nil {
		return nil, "error", []string{"system_profiler is not available at a trusted path"}
	}
	out, err := runCommand(ctx, 120*time.Second, path, "SPApplicationsDataType", "-json")
	if err != nil {
		return nil, "error", []string{"macOS software inventory failed: " + err.Error()}
	}
	var payload struct {
		Apps []struct {
			Name     string `json:"_name"`
			Version  string `json:"version"`
			Pup      string `json:"obtained_from"`
			Location string `json:"path"`
		} `json:"SPApplicationsDataType"`
	}
	if err := json.Unmarshal(out, &payload); err != nil {
		return nil, "error", []string{fmt.Sprintf("parse macOS software inventory: %v", err)}
	}
	items := make([]SoftwareItem, 0, len(payload.Apps))
	for _, app := range payload.Apps {
		if strings.TrimSpace(app.Name) == "" {
			continue
		}
		items = append(items, SoftwareItem{
			Name:      cleanString(app.Name),
			Version:   cleanString(app.Version),
			Publisher: cleanString(app.Pup),
			Source:    "macos-applications",
		})
	}
	return items, "ok", nil
}

func collectPatchUpdates(ctx context.Context) (PatchUpdates, []string) {
	updates := PatchUpdates{Pending: []PendingUpdate{}}
	path, err := findTrustedExecutable("softwareupdate", "/usr/sbin/softwareupdate")
	if err != nil {
		return updates, []string{"softwareupdate not found at a trusted path"}
	}
	out, err := runCommand(ctx, 90*time.Second, path, "-l")
	if err != nil {
		return updates, []string{"softwareupdate scan failed: " + err.Error()}
	}
	for _, line := range strings.Split(string(out), "\n") {
		trimmed := strings.TrimSpace(line)
		if !strings.HasPrefix(trimmed, "* ") {
			continue
		}
		label := strings.TrimSpace(strings.TrimPrefix(trimmed, "* "))
		label = strings.TrimSpace(strings.TrimPrefix(label, "Label:"))
		sev := "other"
		lower := strings.ToLower(label)
		if strings.Contains(lower, "security") || strings.Contains(lower, "xprotect") || strings.Contains(lower, "mrt") {
			sev = "security"
		}
		updates.Pending = append(updates.Pending, PendingUpdate{ID: label, Title: label, Severity: sev})
		if sev == "security" {
			updates.Security++
		}
	}
	return updates, nil
}

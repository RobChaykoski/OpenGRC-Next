//go:build windows

package agent

import (
	"context"
	"encoding/json"
	"fmt"
	"strings"
	"time"
)

const windowsSoftwareScript = `$paths = @(
  'HKLM:\Software\Microsoft\Windows\CurrentVersion\Uninstall\*',
  'HKLM:\Software\WOW6432Node\Microsoft\Windows\CurrentVersion\Uninstall\*',
  'HKCU:\Software\Microsoft\Windows\CurrentVersion\Uninstall\*'
)
$items = @()
foreach ($p in $paths) {
  Get-ItemProperty -Path $p -ErrorAction SilentlyContinue |
    Where-Object { $_.DisplayName } |
    ForEach-Object { $items += [pscustomobject]@{ name = [string]$_.DisplayName; version = [string]$_.DisplayVersion; publisher = [string]$_.Publisher } }
}
ConvertTo-Json -InputObject @($items) -Compress -Depth 3`

const windowsPatchScript = `$session = New-Object -ComObject Microsoft.Update.Session
$searcher = $session.CreateUpdateSearcher()
$result = $searcher.Search("IsInstalled=0 and IsHidden=0")
$items = @()
foreach ($u in $result.Updates) {
  $sev = 'other'
  foreach ($c in $u.Categories) {
    if ($c.Name -match 'Critical') { $sev = 'critical' }
    elseif ($c.Name -match 'Security' -and $sev -ne 'critical') { $sev = 'security' }
  }
  $items += [pscustomobject]@{ id = [string]$u.Identity.UpdateID; title = [string]$u.Title; severity = $sev }
}
$reboot = $false
try { $reboot = [bool]$searcher.RebootRequired } catch {}
[pscustomobject]@{ rebootRequired = $reboot; updates = @($items) } | ConvertTo-Json -Compress -Depth 4`

func collectOSVersion(ctx context.Context) string {
	out, err := runCommand(ctx, 30*time.Second, "powershell.exe", "-NoProfile", "-NonInteractive", "-Command", "(Get-CimInstance Win32_OperatingSystem).Version")
	if err != nil {
		return ""
	}
	return cleanString(string(out))
}

func collectSoftware(ctx context.Context) ([]SoftwareItem, string, []string) {
	out, err := runCommand(ctx, 90*time.Second, "powershell.exe", "-NoProfile", "-NonInteractive", "-Command", windowsSoftwareScript)
	if err != nil {
		return nil, "error", []string{fmt.Sprintf("windows software inventory failed: %v", err)}
	}
	var rows []struct {
		Name      string `json:"name"`
		Version   string `json:"version"`
		Publisher string `json:"publisher"`
	}
	if err := json.Unmarshal([]byte(strings.TrimSpace(string(out))), &rows); err != nil {
		parsed, listErr := parseJSONList[struct {
			Name      string `json:"name"`
			Version   string `json:"version"`
			Publisher string `json:"publisher"`
		}](out)
		if listErr != nil {
			return nil, "error", []string{"parse windows software inventory: " + err.Error()}
		}
		rows = parsed
	}
	items := make([]SoftwareItem, 0, len(rows))
	for _, row := range rows {
		if strings.TrimSpace(row.Name) == "" {
			continue
		}
		items = append(items, SoftwareItem{
			Name:      cleanString(row.Name),
			Version:   cleanString(row.Version),
			Publisher: cleanString(row.Publisher),
			Source:    "windows-uninstall",
		})
	}
	return items, "ok", nil
}

func collectPatchUpdates(ctx context.Context) (PatchUpdates, []string) {
	out, err := runCommand(ctx, 120*time.Second, "powershell.exe", "-NoProfile", "-NonInteractive", "-Command", windowsPatchScript)
	if err != nil {
		return PatchUpdates{}, []string{fmt.Sprintf("windows update scan failed: %v", err)}
	}
	var result struct {
		RebootRequired bool            `json:"rebootRequired"`
		Updates        []PendingUpdate `json:"updates"`
	}
	if err := json.Unmarshal([]byte(strings.TrimSpace(string(out))), &result); err != nil {
		return PatchUpdates{}, []string{"parse windows update scan: " + err.Error()}
	}
	updates := PatchUpdates{RebootRequired: result.RebootRequired, Pending: []PendingUpdate{}}
	for _, u := range result.Updates {
		sev := strings.ToLower(cleanString(u.Severity))
		if sev == "" {
			sev = "other"
		}
		updates.Pending = append(updates.Pending, PendingUpdate{
			ID:       cleanString(u.ID),
			Title:    cleanString(u.Title),
			Severity: sev,
		})
		switch sev {
		case "security":
			updates.Security++
		case "critical":
			updates.Critical++
			updates.Security++
		}
	}
	return updates, nil
}

//go:build windows

package agent

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
)

func applyUpdateJob(ctx context.Context, job UpdateJob) (UpdateJobResult, error) {
	if err := validateUpdateJob(job); err != nil {
		return UpdateJobResult{Success: false, Failed: append([]string{}, job.Identifiers...), Error: err.Error()}, err
	}
	switch job.Kind {
	case "windows_update":
		return applyWindowsUpdates(ctx, job.Identifiers)
	case "winget":
		return applyWingetPackages(ctx, job.Identifiers)
	default:
		err := fmt.Errorf("unsupported update job kind %q", job.Kind)
		return UpdateJobResult{Success: false, Failed: append([]string{}, job.Identifiers...), Error: err.Error()}, err
	}
}

func windowsPowerShellPath() string {
	root := strings.TrimSpace(os.Getenv("SystemRoot"))
	if root == "" {
		root = `C:\Windows`
	}
	candidate := filepath.Join(root, "System32", "WindowsPowerShell", "v1.0", "powershell.exe")
	if info, err := os.Stat(candidate); err == nil && !info.IsDir() {
		return candidate
	}
	if path, err := exec.LookPath("powershell.exe"); err == nil {
		return path
	}
	return "powershell.exe"
}

func applyWindowsUpdates(ctx context.Context, identifiers []string) (UpdateJobResult, error) {
	out, err := runCommand(ctx, maxUpdateApplyTimeout, windowsPowerShellPath(), "-NoProfile", "-NonInteractive", "-Command", windowsUpdateApplyScript(identifiers))
	if err != nil {
		msg := "windows update apply failed"
		var exitErr *exec.ExitError
		if errors.As(err, &exitErr) {
			msg = fmt.Sprintf("windows update apply failed (exit %d)", exitErr.ExitCode())
		}
		return UpdateJobResult{
			Success:   false,
			Installed: []string{},
			Failed:    append([]string{}, identifiers...),
			Error:     msg,
		}, err
	}
	var parsed struct {
		Installed      []string `json:"installed"`
		Failed         []string `json:"failed"`
		RebootRequired bool     `json:"rebootRequired"`
	}
	if err := json.Unmarshal([]byte(strings.TrimSpace(string(out))), &parsed); err != nil {
		return UpdateJobResult{
			Success:   false,
			Installed: []string{},
			Failed:    append([]string{}, identifiers...),
			Error:     "could not parse windows update result",
		}, errors.New("parse windows update apply result")
	}
	if parsed.Installed == nil {
		parsed.Installed = []string{}
	}
	if parsed.Failed == nil {
		parsed.Failed = []string{}
	}
	result := UpdateJobResult{
		Success:        len(parsed.Failed) == 0 && len(parsed.Installed) > 0,
		Installed:      parsed.Installed,
		Failed:         parsed.Failed,
		RebootRequired: parsed.RebootRequired,
	}
	if !result.Success && result.Error == "" {
		result.Error = "one or more updates did not install"
	}
	return result, nil
}

func windowsUpdateApplyScript(identifiers []string) string {
	var quoted []string
	for _, id := range identifiers {
		quoted = append(quoted, "'"+strings.ReplaceAll(id, "'", "''")+"'")
	}
	return `$ids = @(` + strings.Join(quoted, ",") + `)
$result = [ordered]@{ installed = @(); failed = @(); rebootRequired = $false }
$session = New-Object -ComObject Microsoft.Update.Session
$searcher = $session.CreateUpdateSearcher()
$coll = New-Object -ComObject Microsoft.Update.UpdateColl
foreach ($id in $ids) {
  $found = $null
  $r = $searcher.Search("IsInstalled=0 and UpdateID='" + $id + "'")
  if ($r.Updates.Count -gt 0) {
    $found = $r.Updates.Item(0)
  } else {
    $r2 = $searcher.Search("UpdateID='" + $id + "'")
    if ($r2.Updates.Count -gt 0) {
      $existing = $r2.Updates.Item(0)
      if ([bool]$existing.IsInstalled) { $result.installed += $id; continue }
    }
  }
  if ($null -eq $found) { $result.failed += $id; continue }
  if (-not [bool]$found.EulaAccepted) { try { $found.AcceptEula() } catch {} }
  $coll.Add($found) | Out-Null
}
if ($coll.Count -gt 0) {
  $downloader = $session.CreateUpdateDownloader()
  $downloader.Updates = $coll
  $downloader.Download() | Out-Null
  $installer = $session.CreateUpdateInstaller()
  $installer.Updates = $coll
  $install = $installer.Install()
  for ($i = 0; $i -lt $coll.Count; $i++) {
    $uid = [string]$coll.Item($i).Identity.UpdateID
    $code = [int]$install.GetUpdateResult($i).ResultCode
    if ($code -eq 2) { $result.installed += $uid } else { $result.failed += $uid }
  }
  $result.rebootRequired = [bool]$installer.RebootRequired
}
$result | ConvertTo-Json -Compress -Depth 4`
}

func applyWingetPackages(ctx context.Context, identifiers []string) (UpdateJobResult, error) {
	path, err := exec.LookPath("winget")
	if err != nil {
		msg := "winget is not available"
		return UpdateJobResult{
			Success:   false,
			Installed: []string{},
			Failed:    append([]string{}, identifiers...),
			Error:     msg,
		}, errors.New(msg)
	}
	result := UpdateJobResult{
		Success:   true,
		Installed: []string{},
		Failed:    []string{},
	}
	for _, id := range identifiers {
		cctx, cancel := context.WithTimeout(ctx, maxUpdateApplyTimeout)
		cmd := exec.CommandContext(cctx, path, "upgrade", "--id", id, "--exact", "--silent", "--accept-package-agreements", "--accept-source-agreements", "--disable-interactivity")
		cmd.Stdout = nil
		cmd.Stderr = nil
		runErr := cmd.Run()
		cancel()
		if runErr == nil {
			result.Installed = append(result.Installed, id)
			continue
		}
		var exitErr *exec.ExitError
		if errors.As(runErr, &exitErr) {
			code := exitErr.ExitCode()
			switch code {
			case 3010, 1641:
				result.Installed = append(result.Installed, id)
				result.RebootRequired = true
				continue
			default:
				result.Failed = append(result.Failed, id)
				result.Success = false
				if result.Error == "" {
					result.Error = fmt.Sprintf("winget upgrade failed (exit %d)", code)
				}
			}
		} else {
			result.Failed = append(result.Failed, id)
			result.Success = false
			if result.Error == "" {
				result.Error = "winget upgrade failed"
			}
		}
	}
	if len(result.Failed) > 0 {
		result.Success = false
	}
	return result, nil
}

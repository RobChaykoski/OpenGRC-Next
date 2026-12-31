//go:build linux

package agent

import (
	"bufio"
	"context"
	"os"
	"os/exec"
	"strings"
	"time"
)

func collectOSVersion(ctx context.Context) string {
	raw, err := os.ReadFile("/etc/os-release")
	if err == nil {
		for _, line := range strings.Split(string(raw), "\n") {
			if strings.HasPrefix(line, "PRETTY_NAME=") {
				return cleanString(strings.Trim(strings.TrimPrefix(line, "PRETTY_NAME="), `"`))
			}
		}
	}
	return ""
}

func collectSoftware(ctx context.Context) ([]SoftwareItem, string, []string) {
	if path, err := findTrustedExecutable("dpkg-query", "/usr/bin/dpkg-query", "/bin/dpkg-query"); err == nil {
		out, err := runCommand(ctx, 60*time.Second, path, "-W", "-f=${Package}\t${Version}\t${Maintainer}\n")
		if err == nil {
			return parseDelimitedSoftware(string(out), "dpkg"), "ok", nil
		}
	}
	if path, err := findTrustedExecutable("rpm", "/usr/bin/rpm", "/bin/rpm"); err == nil {
		out, err := runCommand(ctx, 60*time.Second, path, "-qa", "--qf", "%{NAME}\t%{VERSION}-%{RELEASE}\t%{VENDOR}\n")
		if err == nil {
			return parseDelimitedSoftware(string(out), "rpm"), "ok", nil
		}
	}
	return nil, "error", []string{"no supported package manager found (dpkg-query or rpm)"}
}

func parseDelimitedSoftware(text, source string) []SoftwareItem {
	items := []SoftwareItem{}
	scanner := bufio.NewScanner(strings.NewReader(text))
	for scanner.Scan() {
		parts := strings.Split(scanner.Text(), "\t")
		if len(parts) == 0 || strings.TrimSpace(parts[0]) == "" {
			continue
		}
		item := SoftwareItem{Name: cleanString(parts[0]), Source: source}
		if len(parts) > 1 {
			item.Version = cleanString(parts[1])
		}
		if len(parts) > 2 {
			item.Publisher = cleanString(parts[2])
		}
		items = append(items, item)
	}
	return items
}

func collectPatchUpdates(ctx context.Context) (PatchUpdates, []string) {
	updates := PatchUpdates{Pending: []PendingUpdate{}}
	if _, err := os.Stat("/var/run/reboot-required"); err == nil {
		updates.RebootRequired = true
	}
	if path, err := findTrustedExecutable("apt-get", "/usr/bin/apt-get", "/bin/apt-get"); err == nil {
		out, err := runCommand(ctx, 90*time.Second, path, "-s", "upgrade")
		if err != nil {
			return updates, []string{"apt update scan failed: " + err.Error()}
		}
		for _, line := range strings.Split(string(out), "\n") {
			if !strings.HasPrefix(line, "Inst ") {
				continue
			}
			sev := "other"
			if strings.Contains(strings.ToLower(line), "security") {
				sev = "security"
			}
			name := strings.Fields(line)
			title := line
			if len(name) > 1 {
				title = name[1]
			}
			updates.Pending = append(updates.Pending, PendingUpdate{ID: title, Title: line, Severity: sev})
			if sev == "security" {
				updates.Security++
			}
		}
		return updates, nil
	}
	if path, err := findTrustedExecutable("dnf", "/usr/bin/dnf", "/bin/dnf"); err == nil {
		out, err := runCommand(ctx, 90*time.Second, path, "-q", "check-update")
		if err != nil {
			if exitErr, ok := err.(*exec.ExitError); !ok || exitErr.ExitCode() != 100 {
				return updates, []string{"dnf update scan failed: " + err.Error()}
			}
		}
		for _, line := range strings.Split(string(out), "\n") {
			fields := strings.Fields(line)
			if len(fields) < 3 || strings.HasPrefix(line, " ") || strings.HasPrefix(line, "Last") {
				continue
			}
			sev := "other"
			if strings.Contains(strings.ToLower(line), "security") {
				sev = "security"
			}
			updates.Pending = append(updates.Pending, PendingUpdate{ID: fields[0], Title: line, Severity: sev})
			if sev == "security" {
				updates.Security++
			}
		}
		return updates, nil
	}
	return updates, []string{"no supported package manager found (apt-get or dnf)"}
}

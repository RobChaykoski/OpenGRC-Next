package agent

import (
	"strconv"
	"strings"
	"time"
)

func EvaluatePolicy(policy Policy, policySha string, host HostInfo, software []SoftwareItem, updates PatchUpdates, errorsList []string) ComplianceReport {
	if errorsList == nil {
		errorsList = []string{}
	}
	results := make([]CheckResult, 0, len(policy.Checks))
	passed, failed := 0, 0

	for _, check := range policy.Checks {
		result := CheckResult{
			ID:     check.ID,
			Title:  check.Title,
			Type:   check.Type,
			Status: "failed",
		}
		if result.Title == "" {
			result.Title = check.ID
		}

		switch check.Type {
		case "software_required":
			result.Expected = check.Name
			if match, ok := findSoftware(software, check.Name); ok {
				result.Actual = displaySoftware(match)
				if versionInRange(match.Version, check.MinVersion, check.MaxVersion) {
					result.Status = "passed"
				} else {
					result.Expected = strings.TrimSpace(check.Name + " " + rangeLabel(check.MinVersion, check.MaxVersion))
				}
			}
		case "software_forbidden":
			result.Expected = "absent: " + check.Name
			if match, ok := findSoftware(software, check.Name); ok {
				result.Actual = displaySoftware(match)
			} else {
				result.Actual = "absent"
				result.Status = "passed"
			}
		case "os_version_min":
			result.Expected = ">= " + check.Value
			result.Actual = host.OSVersion
			if compareVersions(host.OSVersion, check.Value) >= 0 {
				result.Status = "passed"
			}
		default:
			result.Status = "unknown"
		}

		results = append(results, result)
		switch result.Status {
		case "passed":
			passed++
		case "failed":
			failed++
		default:
			// Unknown checks fail closed at the report level.
		}
	}

	unknown := len(results) - passed - failed
	verdict := "passed"
	if failed > 0 || unknown > 0 || len(results) == 0 {
		verdict = "failed"
	}
	if len(errorsList) > 0 {
		verdict = "unknown"
	}

	return ComplianceReport{
		Schema:        SchemaEndpointCompliance,
		GeneratedAt:   time.Now().UTC().Format(time.RFC3339),
		PolicyVersion: policy.Version,
		PolicySha256:  policySha,
		Verdict:       verdict,
		Checks: ComplianceChecks{
			Total:   len(results),
			Passed:  passed,
			Failed:  failed,
			Unknown: unknown,
			Results: results,
		},
		Errors: errorsList,
	}
}

func findSoftware(items []SoftwareItem, name string) (SoftwareItem, bool) {
	want := strings.ToLower(strings.TrimSpace(name))
	for _, item := range items {
		if strings.ToLower(strings.TrimSpace(item.Name)) == want {
			return item, true
		}
	}
	return SoftwareItem{}, false
}

func displaySoftware(item SoftwareItem) string {
	if item.Version == "" {
		return item.Name
	}
	return item.Name + " " + item.Version
}

func rangeLabel(min, max string) string {
	if min != "" && max != "" {
		return min + " - " + max
	}
	if min != "" {
		return ">= " + min
	}
	if max != "" {
		return "<= " + max
	}
	return ""
}

func versionInRange(version, min, max string) bool {
	if min != "" && compareVersions(version, min) < 0 {
		return false
	}
	if max != "" && compareVersions(version, max) > 0 {
		return false
	}
	return true
}

func compareVersions(a, b string) int {
	as := versionSegments(a)
	bs := versionSegments(b)
	n := len(as)
	if len(bs) > n {
		n = len(bs)
	}
	for i := 0; i < n; i++ {
		var x, y string
		if i < len(as) {
			x = as[i]
		}
		if i < len(bs) {
			y = bs[i]
		}
		xi, xerr := strconv.Atoi(x)
		yi, yerr := strconv.Atoi(y)
		if xerr == nil && yerr == nil {
			if xi < yi {
				return -1
			}
			if xi > yi {
				return 1
			}
			continue
		}
		cmp := strings.Compare(strings.ToLower(x), strings.ToLower(y))
		if cmp < 0 {
			return -1
		}
		if cmp > 0 {
			return 1
		}
	}
	return 0
}

func versionSegments(v string) []string {
	v = strings.TrimSpace(v)
	if v == "" {
		return nil
	}
	parts := strings.FieldsFunc(v, func(r rune) bool {
		return r == '.' || r == '-' || r == '_' || r == '+'
	})
	if len(parts) == 0 {
		return []string{v}
	}
	return parts
}

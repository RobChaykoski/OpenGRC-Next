package agent

import "testing"

func TestEvaluatePolicy(t *testing.T) {
	policy := Policy{
		Version: "v1",
		Checks: []PolicyCheck{
			{ID: "req", Type: "software_required", Name: "7-Zip", MinVersion: "24.0"},
			{ID: "forbid", Type: "software_forbidden", Name: "BadApp"},
			{ID: "os", Type: "os_version_min", Value: "10.0.19045"},
		},
	}
	host := HostInfo{Hostname: "test", OS: "windows", OSVersion: "10.0.26100", Arch: "amd64"}
	software := []SoftwareItem{{Name: "7-Zip", Version: "24.08"}, {Name: "Other", Version: "1.0"}}
	report := EvaluatePolicy(policy, "sha", host, software, PatchUpdates{}, nil)
	if report.Verdict != "passed" || report.Checks.Passed != 3 || report.Checks.Failed != 0 {
		t.Fatalf("expected pass, got %+v", report)
	}

	report = EvaluatePolicy(policy, "sha", host, []SoftwareItem{{Name: "BadApp", Version: "1"}}, PatchUpdates{}, nil)
	if report.Verdict != "failed" || report.Checks.Failed != 2 {
		t.Fatalf("expected forbidden and missing required to fail, got %+v", report)
	}
}

func TestCompareVersions(t *testing.T) {
	cases := []struct {
		a, b string
		want int
	}{
		{"24.08", "24.0", 1},
		{"10.0.19045", "10.0.19045", 0},
		{"10.0.19044", "10.0.19045", -1},
		{"1.0", "2.0", -1},
	}
	for _, tc := range cases {
		if got := compareVersions(tc.a, tc.b); got != tc.want {
			t.Fatalf("compareVersions(%q,%q)=%d want %d", tc.a, tc.b, got, tc.want)
		}
	}
}

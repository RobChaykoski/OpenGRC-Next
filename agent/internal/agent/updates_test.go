package agent

import (
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"
)

func testConfig(serverURL string) Config {
	return Config{
		ServerURL:       serverURL,
		Token:           "secret-agent-token",
		AssetIdentifier: "test-laptop",
	}
}

func TestValidateUpdateJobRejectsUnsafeIdentifiers(t *testing.T) {
	cases := []UpdateJob{
		{Kind: "windows_update", Identifiers: []string{"$(whoami)"}},
		{Kind: "windows_update", Identifiers: []string{"11111111-1111-1111-1111-11111111111g"}},
		{Kind: "winget", Identifiers: []string{"7zip.7zip; rm -rf /"}},
		{Kind: "shell", Identifiers: []string{"whoami"}},
		{Kind: "winget", Identifiers: []string{}},
	}
	for i, job := range cases {
		if err := validateUpdateJob(job); err == nil {
			t.Fatalf("case %d accepted invalid job %+v", i, job)
		}
	}
	valid := []UpdateJob{
		{Kind: "windows_update", Identifiers: []string{"11111111-1111-1111-1111-111111111111"}},
		{Kind: "winget", Identifiers: []string{"7zip.7zip"}},
	}
	for i, job := range valid {
		if err := validateUpdateJob(job); err != nil {
			t.Fatalf("case %d rejected valid job: %v", i, err)
		}
	}
}

func TestProcessUpdateJobsClaimsAppliesAndReports(t *testing.T) {
	var claimed, reported bool
	var gotResult UpdateJobResult
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer secret-agent-token" {
			http.Error(w, "unauthorized", http.StatusUnauthorized)
			return
		}
		switch {
		case r.Method == http.MethodGet && r.URL.Path == "/api/v1/agent/update-jobs":
			if r.URL.Query().Get("asset_identifier") != "test-laptop" {
				http.Error(w, "wrong asset", http.StatusBadRequest)
				return
			}
			_ = json.NewEncoder(w).Encode(map[string]any{"data": []map[string]any{{
				"id":          7,
				"kind":        "windows_update",
				"identifiers": []string{"11111111-1111-1111-1111-111111111111"},
				"status":      "approved",
				"claimable":   true,
			}}})
		case r.Method == http.MethodPost && r.URL.Path == "/api/v1/agent/update-jobs/7/claim":
			var body map[string]string
			if err := json.NewDecoder(r.Body).Decode(&body); err != nil || body["asset_identifier"] != "test-laptop" {
				http.Error(w, "bad claim", http.StatusBadRequest)
				return
			}
			claimed = true
			_ = json.NewEncoder(w).Encode(map[string]any{"data": map[string]any{"id": 7, "status": "dispatched"}})
		case r.Method == http.MethodPost && r.URL.Path == "/api/v1/agent/update-jobs/7/result":
			reported = true
			if err := json.NewDecoder(r.Body).Decode(&gotResult); err != nil {
				http.Error(w, "bad result", http.StatusBadRequest)
				return
			}
			_ = json.NewEncoder(w).Encode(map[string]any{"message": "ok"})
		default:
			http.NotFound(w, r)
		}
	}))
	defer server.Close()

	result, err := processUpdateJobs(context.Background(), testConfig(server.URL), func(ctx context.Context, job UpdateJob) (UpdateJobResult, error) {
		if job.ID != 7 {
			t.Fatalf("unexpected job %+v", job)
		}
		return UpdateJobResult{
			Success:        true,
			Installed:      []string{"11111111-1111-1111-1111-111111111111"},
			Failed:         []string{},
			RebootRequired: true,
		}, nil
	})
	if err != nil {
		t.Fatalf("processUpdateJobs error: %v", err)
	}
	if !claimed || !reported || result.Considered != 1 || result.Claimed != 1 || result.Succeeded != 1 || result.Failed != 0 {
		t.Fatalf("unexpected result claimed=%v reported=%v %+v", claimed, reported, result)
	}
	if gotResult.AssetIdentifier != "test-laptop" || !gotResult.Success || !gotResult.RebootRequired || len(gotResult.Installed) != 1 {
		t.Fatalf("unexpected reported result %+v", gotResult)
	}
}

func TestProcessUpdateJobsSkipsClosedWindowAndConflict(t *testing.T) {
	applyCalls := 0
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case r.Method == http.MethodGet:
			future := time.Now().UTC().Add(time.Hour).Format(time.RFC3339)
			_ = json.NewEncoder(w).Encode(map[string]any{"data": []map[string]any{
				{
					"id":                1,
					"kind":              "winget",
					"identifiers":       []string{"7zip.7zip"},
					"status":            "approved",
					"claimable":         true,
					"maintenance_after": future,
				},
				{
					"id":          2,
					"kind":        "winget",
					"identifiers": []string{"7zip.7zip"},
					"status":      "approved",
					"claimable":   false,
				},
				{
					"id":          3,
					"kind":        "winget",
					"identifiers": []string{"7zip.7zip"},
					"status":      "approved",
					"claimable":   true,
				},
			}})
		case r.Method == http.MethodPost && strings.HasSuffix(r.URL.Path, "/claim"):
			http.Error(w, `{"message":"Update job was already claimed."}`, http.StatusConflict)
		default:
			http.NotFound(w, r)
		}
	}))
	defer server.Close()

	result, err := processUpdateJobs(context.Background(), testConfig(server.URL), func(ctx context.Context, job UpdateJob) (UpdateJobResult, error) {
		applyCalls++
		return UpdateJobResult{Success: true, Installed: job.Identifiers}, nil
	})
	if err != nil {
		t.Fatalf("processUpdateJobs error: %v", err)
	}
	if applyCalls != 0 || result.Considered != 3 || result.Claimed != 0 {
		t.Fatalf("unexpected result applyCalls=%d %+v", applyCalls, result)
	}
}

func TestProcessUpdateJobsReportsFailureWithoutLeakingToken(t *testing.T) {
	var gotResult UpdateJobResult
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case r.Method == http.MethodGet:
			_ = json.NewEncoder(w).Encode(map[string]any{"data": []map[string]any{{
				"id":          9,
				"kind":        "winget",
				"identifiers": []string{"7zip.7zip"},
				"status":      "approved",
				"claimable":   true,
			}}})
		case r.Method == http.MethodPost && strings.HasSuffix(r.URL.Path, "/claim"):
			_ = json.NewEncoder(w).Encode(map[string]any{"data": map[string]any{"id": 9, "status": "dispatched"}})
		case r.Method == http.MethodPost && strings.HasSuffix(r.URL.Path, "/result"):
			if err := json.NewDecoder(r.Body).Decode(&gotResult); err != nil {
				t.Fatal(err)
			}
			_ = json.NewEncoder(w).Encode(map[string]any{"message": "ok"})
		default:
			http.NotFound(w, r)
		}
	}))
	defer server.Close()

	result, err := processUpdateJobs(context.Background(), testConfig(server.URL), func(ctx context.Context, job UpdateJob) (UpdateJobResult, error) {
		return UpdateJobResult{Failed: job.Identifiers}, errors.New("update failed")
	})
	if err != nil {
		t.Fatalf("processUpdateJobs error: %v", err)
	}
	if result.Failed != 1 || gotResult.Success || gotResult.Error != "update failed" {
		t.Fatalf("unexpected result %+v reported %+v", result, gotResult)
	}
	body, _ := json.Marshal(gotResult)
	if strings.Contains(string(body), "secret-agent-token") {
		t.Fatal("reported result contained the agent token")
	}
}

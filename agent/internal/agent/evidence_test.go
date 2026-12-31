package agent

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"
)

func TestEvidenceClientPush(t *testing.T) {
	var gotAuth, gotPath string
	var gotBody EvidenceEnvelope
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		gotAuth = r.Header.Get("Authorization")
		gotPath = r.URL.Path
		if err := json.NewDecoder(r.Body).Decode(&gotBody); err != nil {
			t.Errorf("decode body: %v", err)
		}
		w.WriteHeader(http.StatusCreated)
		_, _ = w.Write([]byte(`{"evidenceId":1,"status":"accepted"}`))
	}))
	defer server.Close()

	payload := map[string]any{
		"schema":      SchemaSoftwareInventory,
		"generatedAt": "2026-12-30T12:00:00Z",
		"verdict":     "passed",
		"inventory": map[string]any{
			"collectionStatus": "ok",
			"softwareCount":    1,
			"software":         []map[string]any{{"name": "Example", "version": "1.0"}},
		},
		"errors": []string{},
	}
	client := NewEvidenceClient(server.URL, "test-token", 5*time.Second)
	status, err := client.Push(context.Background(), "software-inventory", "endpoint-inventory:test", "test", payload, "2026-12-30T12:00:00Z")
	if err != nil {
		t.Fatalf("Push error: %v", err)
	}
	if status != http.StatusCreated || gotAuth != "Bearer test-token" || gotPath != "/api/v1/agent/evidence" {
		t.Fatalf("unexpected request status=%d auth=%q path=%q", status, gotAuth, gotPath)
	}
	_, wantDigest, _ := Digest(payload)
	if gotBody.SHA256 != wantDigest || gotBody.EvidenceType != "software-inventory" {
		t.Fatalf("unexpected envelope %+v want sha %s", gotBody, wantDigest)
	}
}

func TestEvidenceClientReportsHTTPFailureWithoutToken(t *testing.T) {
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		http.Error(w, "nope", http.StatusUnprocessableEntity)
	}))
	defer server.Close()
	client := NewEvidenceClient(server.URL, "secret-token", 5*time.Second)
	_, err := client.Push(context.Background(), "software-inventory", "id", "asset", map[string]any{"x": 1}, "2026-12-30T12:00:00Z")
	if err == nil || !strings.Contains(err.Error(), "422") || strings.Contains(err.Error(), "secret-token") {
		t.Fatalf("unexpected error: %v", err)
	}
}

package agent

import (
	"context"
	"crypto/ed25519"
	"crypto/rand"
	"encoding/base64"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"testing"
	"time"
)

func TestFetchPolicyBundleVerifiesAndParses(t *testing.T) {
	payload := []byte(`{"version":"v3","issued_at":"2026-12-30T00:00:00Z","checks":[{"id":"req","type":"software_required","name":"7-Zip"}]}`)
	pub, priv, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	envelope := PolicyBundleEnvelope{
		Schema:    SchemaPolicyBundle,
		Payload:   base64.StdEncoding.EncodeToString(payload),
		Signature: base64.StdEncoding.EncodeToString(ed25519.Sign(priv, payload)),
	}
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/api/v1/agent/policy" || r.Header.Get("Authorization") != "Bearer test-token" {
			http.Error(w, "unauthorized", http.StatusUnauthorized)
			return
		}
		_ = json.NewEncoder(w).Encode(envelope)
	}))
	defer server.Close()

	raw, err := FetchPolicyBundle(context.Background(), server.URL, "test-token", &http.Client{Timeout: 5 * time.Second})
	if err != nil {
		t.Fatalf("FetchPolicyBundle error: %v", err)
	}
	policy, sum, err := ParsePolicyBundle(raw, base64.StdEncoding.EncodeToString(pub), false)
	if err != nil {
		t.Fatalf("ParsePolicyBundle error: %v", err)
	}
	if policy.Version != "v3" || len(policy.Checks) != 1 || sum == "" {
		t.Fatalf("unexpected policy %+v sum=%s", policy, sum)
	}
}

func TestFetchPolicyBundleReportsHTTPFailure(t *testing.T) {
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		http.Error(w, "no policy", http.StatusNotFound)
	}))
	defer server.Close()
	_, err := FetchPolicyBundle(context.Background(), server.URL, "test-token", server.Client())
	if err == nil {
		t.Fatal("expected error for 404")
	}
}

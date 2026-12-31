package agent

import (
	"crypto/ed25519"
	"crypto/rand"
	"encoding/base64"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func signedPolicyFile(t *testing.T, payload []byte) (string, string) {
	t.Helper()
	pub, priv, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	sig := ed25519.Sign(priv, payload)
	env := PolicyBundleEnvelope{
		Schema:    SchemaPolicyBundle,
		Payload:   base64.StdEncoding.EncodeToString(payload),
		Signature: base64.StdEncoding.EncodeToString(sig),
	}
	raw, _ := json.Marshal(env)
	dir := t.TempDir()
	path := filepath.Join(dir, "policy.json")
	if err := os.WriteFile(path, raw, 0o600); err != nil {
		t.Fatal(err)
	}
	return path, base64.StdEncoding.EncodeToString(pub)
}

func TestLoadSignedPolicyBundle(t *testing.T) {
	payload := []byte(`{"version":"2026-12-30.1","issued_at":"2026-12-30T00:00:00Z","checks":[{"id":"req-7zip","type":"software_required","name":"7-Zip","min_version":"24.0","title":"7-Zip installed"}]}`)
	path, pub := signedPolicyFile(t, payload)
	policy, sum, err := LoadPolicyBundle(path, pub, false)
	if err != nil {
		t.Fatalf("LoadPolicyBundle error: %v", err)
	}
	if policy.Version != "2026-12-30.1" || len(policy.Checks) != 1 || sum == "" {
		t.Fatalf("unexpected policy: %+v sum=%s", policy, sum)
	}
}

func TestPolicyRejectsTamperedOrUnsignedBundle(t *testing.T) {
	payload := []byte(`{"version":"v1","checks":[{"id":"forbid","type":"software_forbidden","name":"BadApp"}]}`)
	path, pub := signedPolicyFile(t, payload)
	raw, _ := os.ReadFile(path)
	var env PolicyBundleEnvelope
	if err := json.Unmarshal(raw, &env); err != nil {
		t.Fatal(err)
	}
	env.Payload = base64.StdEncoding.EncodeToString([]byte(`{"version":"v1","checks":[{"id":"forbid","type":"software_forbidden","name":"DifferentApp"}]}`))
	tampered, _ := json.Marshal(env)
	if err := os.WriteFile(path, tampered, 0o600); err != nil {
		t.Fatal(err)
	}
	if _, _, err := LoadPolicyBundle(path, pub, false); err == nil {
		t.Fatal("tampered bundle was accepted")
	}
	if _, _, err := LoadPolicyBundle(path, "", false); err == nil {
		t.Fatal("unsigned bundle was accepted without lab override")
	}
}

func TestPolicyRejectsUnknownCheckType(t *testing.T) {
	payload := []byte(`{"version":"v1","checks":[{"id":"x","type":"run_shell","name":"whoami"}]}`)
	path, pub := signedPolicyFile(t, payload)
	if _, _, err := LoadPolicyBundle(path, pub, false); err == nil {
		t.Fatal("unknown check type was accepted")
	}
}

func TestPolicyRejectsOversizedBundle(t *testing.T) {
	raw := make([]byte, maxPolicyBundleBytes+1)
	for i := range raw {
		raw[i] = 'x'
	}
	if _, _, err := ParsePolicyBundle(raw, "", true); err == nil || !strings.Contains(err.Error(), "exceeds 4 MiB") {
		t.Fatalf("oversized bundle error = %v", err)
	}
}

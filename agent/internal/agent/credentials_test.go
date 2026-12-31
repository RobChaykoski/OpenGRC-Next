package agent

import (
	"context"
	"crypto/ed25519"
	"crypto/mldsa"
	"crypto/rand"
	"encoding/base64"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"path/filepath"
	"testing"
	"time"
)

func TestEnrollSavesDeviceCredentialsAndKeys(t *testing.T) {
	var got map[string]string
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/api/v1/agent/enroll" || r.Method != http.MethodPost {
			http.NotFound(w, r)
			return
		}
		if err := json.NewDecoder(r.Body).Decode(&got); err != nil {
			t.Errorf("decode enroll body: %v", err)
		}
		_ = json.NewEncoder(w).Encode(map[string]any{"data": map[string]any{
			"device_id":        42,
			"client_id":        "endpoint-test",
			"asset_identifier": "test-laptop",
			"alg":              AgentCredentialAlgorithm,
			"token":            "ogr_agent_newtoken",
			"expires_at":       "2027-01-01T00:00:00Z",
		}})
	}))
	defer server.Close()

	dir := t.TempDir()
	cfg := Config{
		ServerURL:       server.URL,
		EnrollmentToken: "ogr_enroll_one",
		AssetIdentifier: "test-laptop",
		SourcePath:      filepath.Join(dir, "agent.json"),
	}
	creds, path, err := Enroll(context.Background(), cfg)
	if err != nil {
		t.Fatalf("Enroll error: %v", err)
	}
	if path != filepath.Join(dir, "device-credentials.json") || creds.DeviceID != 42 || creds.Token != "ogr_agent_newtoken" {
		t.Fatalf("unexpected enrollment %+v path=%s", creds, path)
	}
	if got["alg"] != AgentCredentialAlgorithm || got["asset_identifier"] != "test-laptop" || got["enrollment_token"] != "ogr_enroll_one" {
		t.Fatalf("unexpected enroll request %+v", got)
	}
	edPub, err := base64.StdEncoding.DecodeString(got["ed25519_public_key"])
	if err != nil || len(edPub) != ed25519.PublicKeySize {
		t.Fatalf("invalid ed25519 public key in enroll request")
	}
	mlPub, err := base64.StdEncoding.DecodeString(got["mldsa65_public_key"])
	if err != nil || len(mlPub) != mldsa.MLDSA65().PublicKeySize() {
		t.Fatalf("invalid mldsa65 public key in enroll request")
	}

	loaded, err := LoadDeviceCredentials(path)
	if err != nil {
		t.Fatalf("LoadDeviceCredentials error: %v", err)
	}
	if loaded.Token != creds.Token || loaded.DeviceID != 42 || loaded.Ed25519PrivateKey == "" || loaded.Mldsa65PrivateKey == "" {
		t.Fatalf("unexpected loaded credentials %+v", loaded)
	}
}

func TestRenewCredentialsSignsBoundMessageAndPersistsNewToken(t *testing.T) {
	edSeed := make([]byte, ed25519.SeedSize)
	_, _ = rand.Read(edSeed)
	edPriv := ed25519.NewKeyFromSeed(edSeed)
	mlSeed := make([]byte, mldsa.PrivateKeySize)
	_, _ = rand.Read(mlSeed)
	mlPriv, err := mldsa.NewPrivateKey(mldsa.MLDSA65(), mlSeed)
	if err != nil {
		t.Fatal(err)
	}

	dir := t.TempDir()
	path := filepath.Join(dir, "device-credentials.json")
	creds := DeviceCredentials{
		DeviceID:          7,
		ClientID:          "endpoint-test",
		AssetIdentifier:   "test-laptop",
		Alg:               AgentCredentialAlgorithm,
		Token:             "ogr_agent_old",
		ExpiresAt:         "2027-01-01T00:00:00Z",
		Ed25519PrivateKey: base64.StdEncoding.EncodeToString(edSeed),
		Mldsa65PrivateKey: base64.StdEncoding.EncodeToString(mlSeed),
	}
	if err := SaveDeviceCredentials(path, creds); err != nil {
		t.Fatal(err)
	}

	nonce := "test-nonce-123"
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer ogr_agent_old" {
			http.Error(w, "unauthorized", http.StatusUnauthorized)
			return
		}
		switch r.URL.Path {
		case "/api/v1/agent/credentials/challenge":
			_ = json.NewEncoder(w).Encode(map[string]any{"data": map[string]any{
				"device_id": 7, "nonce": nonce, "expires_at": "2027-01-01T00:00:00Z",
			}})
		case "/api/v1/agent/credentials/renew":
			var body map[string]string
			if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
				t.Errorf("decode renew: %v", err)
			}
			message := []byte("opengrc.agent.renew/v1\n7\n" + nonce)
			edSig, _ := base64.StdEncoding.DecodeString(body["ed25519_signature"])
			mlSig, _ := base64.StdEncoding.DecodeString(body["mldsa65_signature"])
			if !ed25519.Verify(edPriv.Public().(ed25519.PublicKey), message, edSig) {
				http.Error(w, "bad ed25519", http.StatusUnauthorized)
				return
			}
			if err := mldsa.Verify(mlPriv.PublicKey(), message, mlSig, nil); err != nil {
				http.Error(w, "bad mldsa", http.StatusUnauthorized)
				return
			}
			_ = json.NewEncoder(w).Encode(map[string]any{"data": map[string]any{
				"device_id": 7, "token": "ogr_agent_new", "expires_at": "2027-01-02T00:00:00Z",
			}})
		default:
			http.NotFound(w, r)
		}
	}))
	defer server.Close()

	cfg := Config{
		ServerURL:             server.URL,
		Token:                 creds.Token,
		DeviceCredentialsFile: path,
		DeviceCredentials:     &creds,
	}
	if err := RenewCredentials(context.Background(), &cfg); err != nil {
		t.Fatalf("RenewCredentials error: %v", err)
	}
	if cfg.Token != "ogr_agent_new" {
		t.Fatalf("config token was not updated: %q", cfg.Token)
	}
	loaded, err := LoadDeviceCredentials(path)
	if err != nil {
		t.Fatal(err)
	}
	if loaded.Token != "ogr_agent_new" || loaded.ExpiresAt != "2027-01-02T00:00:00Z" {
		t.Fatalf("renewed credentials not persisted: %+v", loaded)
	}
}

func TestCredentialNeedsRenewal(t *testing.T) {
	now := time.Date(2027, 1, 1, 0, 0, 0, 0, time.UTC)
	creds := DeviceCredentials{ExpiresAt: "2027-01-01T07:00:00Z"}
	if CredentialNeedsRenewal(creds, now, 6*time.Hour) {
		t.Fatal("credential with 7h left should not renew yet")
	}
	creds.ExpiresAt = "2027-01-01T05:00:00Z"
	if !CredentialNeedsRenewal(creds, now, 6*time.Hour) {
		t.Fatal("credential with 5h left should renew")
	}
	creds.ExpiresAt = "not-a-date"
	if !CredentialNeedsRenewal(creds, now, 6*time.Hour) {
		t.Fatal("unparseable expiry must fail safe and renew")
	}
}

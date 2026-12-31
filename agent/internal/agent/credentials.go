package agent

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"crypto/mldsa"
	"crypto/rand"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"time"
)

const (
	AgentCredentialAlgorithm = "hybrid-ed25519-mldsa65-v1"
	renewalMessagePrefix     = "opengrc.agent.renew/v1"
	defaultRenewBefore       = 6 * time.Hour
)

type DeviceCredentials struct {
	DeviceID          int    `json:"device_id"`
	ClientID          string `json:"client_id"`
	AssetIdentifier   string `json:"asset_identifier,omitempty"`
	Alg               string `json:"alg"`
	Token             string `json:"token"`
	ExpiresAt         string `json:"expires_at"`
	Ed25519PrivateKey string `json:"ed25519_private_key"`
	Mldsa65PrivateKey string `json:"mldsa65_private_key"`
}

func (c Config) CredentialsPath() string {
	if strings.TrimSpace(c.DeviceCredentialsFile) != "" {
		return c.DeviceCredentialsFile
	}
	if c.SourcePath != "" {
		return filepath.Join(filepath.Dir(c.SourcePath), "device-credentials.json")
	}
	return "device-credentials.json"
}

func LoadDeviceCredentials(path string) (DeviceCredentials, error) {
	raw, err := readSecureFile(path)
	if err != nil {
		return DeviceCredentials{}, fmt.Errorf("read device credentials: %w", err)
	}
	var creds DeviceCredentials
	if err := json.Unmarshal(raw, &creds); err != nil {
		return DeviceCredentials{}, errors.New("parse device credentials failed")
	}
	if creds.DeviceID <= 0 || strings.TrimSpace(creds.ClientID) == "" || strings.TrimSpace(creds.Token) == "" {
		return DeviceCredentials{}, errors.New("device credentials are incomplete")
	}
	if creds.Alg != AgentCredentialAlgorithm {
		return DeviceCredentials{}, fmt.Errorf("unsupported device credential algorithm %q", creds.Alg)
	}
	return creds, nil
}

func SaveDeviceCredentials(path string, creds DeviceCredentials) error {
	if strings.TrimSpace(creds.Token) == "" || creds.DeviceID <= 0 {
		return errors.New("refusing to save incomplete device credentials")
	}
	raw, err := json.MarshalIndent(creds, "", "  ")
	if err != nil {
		return err
	}
	return writeSecureFile(path, raw)
}

// Enroll exchanges a one-time enrollment token for a device id, pinned hybrid
// public keys and the first short-lived access token. The plaintext token and
// private key seeds are written only to the protected credentials file.
func Enroll(ctx context.Context, cfg Config) (DeviceCredentials, string, error) {
	if err := validateServerURL(cfg.ServerURL); err != nil {
		return DeviceCredentials{}, "", err
	}
	if strings.TrimSpace(cfg.EnrollmentToken) == "" {
		return DeviceCredentials{}, "", errors.New("enrollment_token is required (or OPENGRC_ENROLLMENT_TOKEN)")
	}
	if strings.TrimSpace(cfg.AssetIdentifier) == "" {
		return DeviceCredentials{}, "", errors.New("asset_identifier is required")
	}

	seed := make([]byte, mldsa.PrivateKeySize)
	if _, err := rand.Read(seed); err != nil {
		return DeviceCredentials{}, "", err
	}
	mlPriv, err := mldsa.NewPrivateKey(mldsa.MLDSA65(), seed)
	if err != nil {
		return DeviceCredentials{}, "", err
	}
	edSeed := make([]byte, ed25519.SeedSize)
	if _, err := rand.Read(edSeed); err != nil {
		return DeviceCredentials{}, "", err
	}
	edPriv := ed25519.NewKeyFromSeed(edSeed)
	edPub := edPriv.Public().(ed25519.PublicKey)

	hostname, _ := os.Hostname()
	body := map[string]string{
		"enrollment_token":   strings.TrimSpace(cfg.EnrollmentToken),
		"asset_identifier":   cfg.AssetIdentifier,
		"hostname":           hostname,
		"os":                 runtimeOS(),
		"arch":               runtimeArch(),
		"alg":                AgentCredentialAlgorithm,
		"ed25519_public_key": base64.StdEncoding.EncodeToString(edPub),
		"mldsa65_public_key": base64.StdEncoding.EncodeToString(mlPriv.PublicKey().Bytes()),
	}
	rawBody, err := json.Marshal(body)
	if err != nil {
		return DeviceCredentials{}, "", err
	}

	req, err := http.NewRequestWithContext(ctx, http.MethodPost, strings.TrimRight(cfg.ServerURL, "/")+"/api/v1/agent/enroll", bytes.NewReader(rawBody))
	if err != nil {
		return DeviceCredentials{}, "", err
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json")
	client := &http.Client{Timeout: cfg.Timeout()}
	resp, err := client.Do(req)
	if err != nil {
		return DeviceCredentials{}, "", fmt.Errorf("enrollment request failed: %w", err)
	}
	defer resp.Body.Close()
	respBody, err := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	if err != nil {
		return DeviceCredentials{}, "", fmt.Errorf("read enrollment response: %w", err)
	}
	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		return DeviceCredentials{}, "", fmt.Errorf("enrollment failed (HTTP %d)", resp.StatusCode)
	}
	var parsed struct {
		Data struct {
			DeviceID        int    `json:"device_id"`
			ClientID        string `json:"client_id"`
			AssetIdentifier string `json:"asset_identifier"`
			Alg             string `json:"alg"`
			Token           string `json:"token"`
			ExpiresAt       string `json:"expires_at"`
		} `json:"data"`
	}
	if err := json.Unmarshal(respBody, &parsed); err != nil {
		return DeviceCredentials{}, "", errors.New("parse enrollment response failed")
	}
	if parsed.Data.DeviceID <= 0 || parsed.Data.Token == "" || parsed.Data.Alg != AgentCredentialAlgorithm {
		return DeviceCredentials{}, "", errors.New("enrollment response is incomplete")
	}
	creds := DeviceCredentials{
		DeviceID:          parsed.Data.DeviceID,
		ClientID:          parsed.Data.ClientID,
		AssetIdentifier:   parsed.Data.AssetIdentifier,
		Alg:               parsed.Data.Alg,
		Token:             parsed.Data.Token,
		ExpiresAt:         parsed.Data.ExpiresAt,
		Ed25519PrivateKey: base64.StdEncoding.EncodeToString(edSeed),
		Mldsa65PrivateKey: base64.StdEncoding.EncodeToString(seed),
	}
	path := cfg.CredentialsPath()
	if err := SaveDeviceCredentials(path, creds); err != nil {
		return DeviceCredentials{}, "", fmt.Errorf("save device credentials: %w", err)
	}
	return creds, path, nil
}

// EnsureCredentialFresh renews a device credential before expiry. Legacy
// static tokens are left untouched.
func EnsureCredentialFresh(ctx context.Context, cfg *Config) error {
	if cfg == nil || cfg.DeviceCredentials == nil {
		return nil
	}
	if !CredentialNeedsRenewal(*cfg.DeviceCredentials, time.Now().UTC(), defaultRenewBefore) {
		return nil
	}
	return RenewCredentials(ctx, cfg)
}

func CredentialNeedsRenewal(creds DeviceCredentials, now time.Time, before time.Duration) bool {
	expires, err := parseCredentialTime(creds.ExpiresAt)
	if err != nil {
		return true
	}
	return now.Add(before).After(expires)
}

// RenewCredentials requests a fresh server nonce, signs the bound message with
// both device keys and atomically replaces the stored access token.
func RenewCredentials(ctx context.Context, cfg *Config) error {
	if cfg == nil || cfg.DeviceCredentials == nil {
		return errors.New("device credentials are required for renewal")
	}
	if err := validateServerURL(cfg.ServerURL); err != nil {
		return err
	}
	creds := cfg.DeviceCredentials
	edSeed, err := base64.StdEncoding.DecodeString(creds.Ed25519PrivateKey)
	if err != nil || len(edSeed) != ed25519.SeedSize {
		return errors.New("device ed25519 key is invalid")
	}
	mlSeed, err := base64.StdEncoding.DecodeString(creds.Mldsa65PrivateKey)
	if err != nil || len(mlSeed) != mldsa.PrivateKeySize {
		return errors.New("device mldsa65 key is invalid")
	}
	edPriv := ed25519.NewKeyFromSeed(edSeed)
	mlPriv, err := mldsa.NewPrivateKey(mldsa.MLDSA65(), mlSeed)
	if err != nil {
		return errors.New("device mldsa65 key could not be loaded")
	}

	base := strings.TrimRight(cfg.ServerURL, "/")
	client := &http.Client{Timeout: cfg.Timeout()}

	challengeResp, err := credentialRequest(ctx, client, http.MethodPost, base+"/api/v1/agent/credentials/challenge", creds.Token, nil)
	if err != nil {
		return err
	}
	var challenge struct {
		Data struct {
			DeviceID int    `json:"device_id"`
			Nonce    string `json:"nonce"`
			Expires  string `json:"expires_at"`
		} `json:"data"`
	}
	if err := json.Unmarshal(challengeResp, &challenge); err != nil || challenge.Data.DeviceID != creds.DeviceID || challenge.Data.Nonce == "" {
		return errors.New("credential challenge response was invalid")
	}

	message := []byte(fmt.Sprintf("%s\n%d\n%s", renewalMessagePrefix, creds.DeviceID, challenge.Data.Nonce))
	edSig := ed25519.Sign(edPriv, message)
	mlSig, err := mlPriv.Sign(rand.Reader, message, nil)
	if err != nil {
		return errors.New("device mldsa65 signature failed")
	}
	renewBody, err := json.Marshal(map[string]string{
		"nonce":             challenge.Data.Nonce,
		"ed25519_signature": base64.StdEncoding.EncodeToString(edSig),
		"mldsa65_signature": base64.StdEncoding.EncodeToString(mlSig),
	})
	if err != nil {
		return err
	}
	renewResp, err := credentialRequest(ctx, client, http.MethodPost, base+"/api/v1/agent/credentials/renew", creds.Token, renewBody)
	if err != nil {
		return err
	}
	var renewed struct {
		Data struct {
			DeviceID int    `json:"device_id"`
			Token    string `json:"token"`
			Expires  string `json:"expires_at"`
		} `json:"data"`
	}
	if err := json.Unmarshal(renewResp, &renewed); err != nil || renewed.Data.DeviceID != creds.DeviceID || renewed.Data.Token == "" {
		return errors.New("credential renewal response was invalid")
	}
	creds.Token = renewed.Data.Token
	creds.ExpiresAt = renewed.Data.Expires
	if err := SaveDeviceCredentials(cfg.CredentialsPath(), *creds); err != nil {
		return fmt.Errorf("save renewed credentials: %w", err)
	}
	cfg.Token = creds.Token
	return nil
}

func credentialRequest(ctx context.Context, client *http.Client, method, url, token string, body []byte) ([]byte, error) {
	var reader io.Reader
	if body != nil {
		reader = bytes.NewReader(body)
	}
	req, err := http.NewRequestWithContext(ctx, method, url, reader)
	if err != nil {
		return nil, err
	}
	req.Header.Set("Authorization", "Bearer "+token)
	req.Header.Set("Accept", "application/json")
	if body != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	resp, err := client.Do(req)
	if err != nil {
		return nil, fmt.Errorf("credential request failed: %w", err)
	}
	defer resp.Body.Close()
	respBody, err := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	if err != nil {
		return nil, fmt.Errorf("read credential response: %w", err)
	}
	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		return nil, fmt.Errorf("credential request failed (HTTP %d)", resp.StatusCode)
	}
	return respBody, nil
}

func parseCredentialTime(value string) (time.Time, error) {
	value = strings.TrimSpace(value)
	if t, err := time.Parse(time.RFC3339, value); err == nil {
		return t, nil
	}
	return time.Parse(time.RFC3339Nano, value)
}

package agent

import (
	"context"
	"crypto/ed25519"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"strings"
	"time"
)

const maxPolicyBundleBytes = 4 << 20

type PolicyBundleEnvelope struct {
	Schema    string `json:"schema"`
	Payload   string `json:"payload"`
	Signature string `json:"signature"`
}

func LoadPolicyBundle(path, publicKeyBase64 string, allowUnsigned bool) (Policy, string, error) {
	info, err := os.Stat(path)
	if err != nil {
		return Policy{}, "", fmt.Errorf("read policy bundle: %w", err)
	}
	if info.Size() > maxPolicyBundleBytes {
		return Policy{}, "", errors.New("policy bundle exceeds 4 MiB limit")
	}
	raw, err := os.ReadFile(path)
	if err != nil {
		return Policy{}, "", fmt.Errorf("read policy bundle: %w", err)
	}
	return ParsePolicyBundle(raw, publicKeyBase64, allowUnsigned)
}

func ParsePolicyBundle(raw []byte, publicKeyBase64 string, allowUnsigned bool) (Policy, string, error) {
	if len(raw) > maxPolicyBundleBytes {
		return Policy{}, "", errors.New("policy bundle exceeds 4 MiB limit")
	}
	var env PolicyBundleEnvelope
	if err := json.Unmarshal(raw, &env); err != nil {
		return Policy{}, "", fmt.Errorf("parse policy bundle: %w", err)
	}
	if env.Schema != SchemaPolicyBundle {
		return Policy{}, "", fmt.Errorf("unsupported policy bundle schema %q", env.Schema)
	}
	payload, err := base64.StdEncoding.DecodeString(strings.TrimSpace(env.Payload))
	if err != nil {
		return Policy{}, "", fmt.Errorf("decode policy payload: %w", err)
	}

	key := strings.TrimSpace(publicKeyBase64)
	if key == "" {
		if !allowUnsigned {
			return Policy{}, "", errors.New("policy_public_key is required; unsigned policies are refused")
		}
	} else {
		pubKey, err := base64.StdEncoding.DecodeString(key)
		if err != nil || len(pubKey) != ed25519.PublicKeySize {
			return Policy{}, "", errors.New("policy_public_key must be a base64 Ed25519 public key")
		}
		sig, err := base64.StdEncoding.DecodeString(strings.TrimSpace(env.Signature))
		if err != nil || len(sig) != ed25519.SignatureSize {
			return Policy{}, "", errors.New("policy signature is missing or malformed")
		}
		if !ed25519.Verify(ed25519.PublicKey(pubKey), payload, sig) {
			return Policy{}, "", errors.New("policy signature verification failed")
		}
	}

	var policy Policy
	if err := json.Unmarshal(payload, &policy); err != nil {
		return Policy{}, "", fmt.Errorf("parse policy payload: %w", err)
	}
	if strings.TrimSpace(policy.Version) == "" {
		return Policy{}, "", errors.New("policy version is required")
	}
	if len(policy.Checks) == 0 {
		return Policy{}, "", errors.New("policy must define at least one check")
	}
	seen := map[string]bool{}
	for i := range policy.Checks {
		check := &policy.Checks[i]
		check.ID = strings.TrimSpace(check.ID)
		check.Type = strings.TrimSpace(check.Type)
		check.Name = strings.TrimSpace(check.Name)
		check.Value = strings.TrimSpace(check.Value)
		if check.ID == "" {
			return Policy{}, "", fmt.Errorf("policy check %d has no id", i)
		}
		if seen[check.ID] {
			return Policy{}, "", fmt.Errorf("duplicate policy check id %q", check.ID)
		}
		seen[check.ID] = true
		switch check.Type {
		case "software_required", "software_forbidden":
			if check.Name == "" {
				return Policy{}, "", fmt.Errorf("policy check %q requires name", check.ID)
			}
		case "os_version_min":
			if check.Value == "" {
				return Policy{}, "", fmt.Errorf("policy check %q requires value", check.ID)
			}
		default:
			return Policy{}, "", fmt.Errorf("unsupported policy check type %q", check.Type)
		}
	}

	sum := sha256.Sum256(payload)
	return policy, hex.EncodeToString(sum[:]), nil
}

// FetchPolicyBundle reads the latest signed policy bundle from OpenGRC.
func FetchPolicyBundle(ctx context.Context, serverURL, token string, client *http.Client) ([]byte, error) {
	url := strings.TrimRight(serverURL, "/") + "/api/v1/agent/policy"
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
	if err != nil {
		return nil, err
	}
	req.Header.Set("Authorization", "Bearer "+token)
	req.Header.Set("Accept", "application/json")
	if client == nil {
		client = &http.Client{Timeout: 30 * time.Second}
	}
	resp, err := client.Do(req)
	if err != nil {
		return nil, fmt.Errorf("fetch policy: %w", err)
	}
	defer resp.Body.Close()
	body, err := io.ReadAll(io.LimitReader(resp.Body, maxPolicyBundleBytes+1))
	if err != nil {
		return nil, fmt.Errorf("read policy response: %w", err)
	}
	if len(body) > maxPolicyBundleBytes {
		return nil, errors.New("policy response exceeds 4 MiB limit")
	}
	if resp.StatusCode != http.StatusOK {
		if len(body) > 300 {
			body = body[:300]
		}
		return nil, fmt.Errorf("fetch policy failed (HTTP %d): %s", resp.StatusCode, strings.TrimSpace(string(body)))
	}
	return body, nil
}

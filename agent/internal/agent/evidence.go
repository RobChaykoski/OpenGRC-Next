package agent

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"net/http"
	"strings"
	"time"
)

type EvidenceClient struct {
	BaseURL    string
	Token      string
	HTTPClient *http.Client
}

type EvidenceEnvelope struct {
	ID              string `json:"id"`
	SHA256          string `json:"sha256"`
	EvidenceType    string `json:"evidenceType"`
	CapturedAt      string `json:"capturedAt"`
	AssetIdentifier string `json:"assetIdentifier,omitempty"`
	Evidence        any    `json:"evidence"`
}

func NewEvidenceClient(baseURL, token string, timeout time.Duration) *EvidenceClient {
	return &EvidenceClient{
		BaseURL: strings.TrimRight(baseURL, "/"),
		Token:   token,
		HTTPClient: &http.Client{
			Timeout: timeout,
		},
	}
}

func (c *EvidenceClient) Push(ctx context.Context, evidenceType, id, assetIdentifier string, evidence any, capturedAt string) (int, error) {
	_, digest, err := Digest(evidence)
	if err != nil {
		return 0, err
	}
	envelope := EvidenceEnvelope{
		ID:              id,
		SHA256:          digest,
		EvidenceType:    evidenceType,
		CapturedAt:      capturedAt,
		AssetIdentifier: assetIdentifier,
		Evidence:        evidence,
	}
	body, err := CanonicalJSON(envelope)
	if err != nil {
		return 0, err
	}

	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.BaseURL+"/api/v1/agent/evidence", bytes.NewReader(body))
	if err != nil {
		return 0, err
	}
	req.Header.Set("Authorization", "Bearer "+c.Token)
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json")

	resp, err := c.HTTPClient.Do(req)
	if err != nil {
		return 0, fmt.Errorf("push %s: %w", evidenceType, err)
	}
	defer resp.Body.Close()
	respBody, _ := io.ReadAll(io.LimitReader(resp.Body, 2048))
	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		if len(respBody) > 512 {
			respBody = respBody[:512]
		}
		return resp.StatusCode, fmt.Errorf("push %s failed (HTTP %d): %s", evidenceType, resp.StatusCode, strings.TrimSpace(string(respBody)))
	}
	return resp.StatusCode, nil
}

var ErrNoEvidence = errors.New("no evidence produced")

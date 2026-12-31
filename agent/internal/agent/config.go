package agent

import (
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"runtime"
	"strings"
	"time"
)

type Config struct {
	ServerURL             string             `json:"server_url"`
	Token                 string             `json:"token,omitempty"`
	DeviceCredentialsFile string             `json:"device_credentials_file,omitempty"`
	EnrollmentToken       string             `json:"enrollment_token,omitempty"`
	PolicyFile            string             `json:"policy_file,omitempty"`
	PolicyPublicKey       string             `json:"policy_public_key,omitempty"`
	AllowUnsignedPolicy   bool               `json:"allow_unsigned_policy,omitempty"`
	IntervalSeconds       int                `json:"interval_seconds,omitempty"`
	AssetIdentifier       string             `json:"asset_identifier,omitempty"`
	SourcePath            string             `json:"-"`
	DeviceCredentials     *DeviceCredentials `json:"-"`
}

func LoadConfig(path string) (Config, error) {
	if path == "" {
		return Config{}, errors.New("config path is required")
	}
	info, err := os.Stat(path)
	if err != nil {
		return Config{}, fmt.Errorf("stat config: %w", err)
	}
	if runtime.GOOS != "windows" && info.Mode().Perm()&0o077 != 0 {
		return Config{}, errors.New("config file must not be readable by group or others (chmod 600)")
	}
	raw, err := os.ReadFile(path)
	if err != nil {
		return Config{}, fmt.Errorf("read config: %w", err)
	}
	raw = []byte(strings.TrimPrefix(string(raw), "\ufeff"))
	var cfg Config
	decoder := json.NewDecoder(strings.NewReader(string(raw)))
	decoder.DisallowUnknownFields()
	if err := decoder.Decode(&cfg); err != nil {
		return Config{}, fmt.Errorf("parse config: %w", err)
	}
	if envToken := strings.TrimSpace(os.Getenv("OPENGRC_AGENT_TOKEN")); envToken != "" {
		cfg.Token = envToken
	}
	if envEnrollment := strings.TrimSpace(os.Getenv("OPENGRC_ENROLLMENT_TOKEN")); envEnrollment != "" {
		cfg.EnrollmentToken = envEnrollment
	}
	if envCredentials := strings.TrimSpace(os.Getenv("OPENGRC_AGENT_CREDENTIALS")); envCredentials != "" {
		cfg.DeviceCredentialsFile = envCredentials
	}
	cfg.SourcePath = path
	cfg.ServerURL = strings.TrimRight(strings.TrimSpace(cfg.ServerURL), "/")
	cfg.Token = strings.TrimSpace(cfg.Token)
	cfg.EnrollmentToken = strings.TrimSpace(cfg.EnrollmentToken)
	if cfg.IntervalSeconds <= 0 {
		cfg.IntervalSeconds = 3600
	}
	if cfg.AssetIdentifier == "" {
		hostname, _ := os.Hostname()
		cfg.AssetIdentifier = hostname
	}
	credentialPath := cfg.CredentialsPath()
	if info, err := os.Stat(credentialPath); err == nil && !info.IsDir() {
		creds, err := LoadDeviceCredentials(credentialPath)
		if err != nil {
			return Config{}, err
		}
		cfg.DeviceCredentials = &creds
		cfg.Token = creds.Token
		if creds.AssetIdentifier != "" {
			cfg.AssetIdentifier = creds.AssetIdentifier
		}
	}
	return cfg, nil
}

func (c Config) ValidateForPush() error {
	if c.ServerURL == "" {
		return errors.New("server_url is required")
	}
	lower := strings.ToLower(c.ServerURL)
	if !strings.HasPrefix(lower, "https://") {
		if !strings.HasPrefix(lower, "http://127.0.0.1") && !strings.HasPrefix(lower, "http://localhost") && !strings.HasPrefix(lower, "http://[::1]") {
			return errors.New("server_url must use https (loopback http is allowed for tests)")
		}
	}
	if c.Token == "" {
		return errors.New("token is required (or OPENGRC_AGENT_TOKEN)")
	}
	if c.AssetIdentifier == "" {
		return errors.New("asset_identifier is required")
	}
	return nil
}

func (c Config) Timeout() time.Duration {
	return 30 * time.Second
}

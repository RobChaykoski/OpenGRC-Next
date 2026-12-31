package main

import (
	"context"
	"encoding/json"
	"flag"
	"fmt"
	"os"
	"os/signal"
	"syscall"
	"time"

	"github.com/opengrc/opengrc/agent/internal/agent"
)

const version = "0.1.0-dev"

func main() {
	if len(os.Args) < 2 {
		usage()
		os.Exit(2)
	}
	cmd := os.Args[1]
	args := os.Args[2:]

	switch cmd {
	case "version":
		fmt.Println(version)
	case "inventory":
		runLocal(args, "inventory")
	case "check":
		runLocal(args, "check")
	case "enroll":
		runEnroll(args)
	case "renew":
		runRenew(args)
	case "once":
		runOnce(args, false)
	case "run":
		runLoop(args)
	default:
		usage()
		os.Exit(2)
	}
}

func usage() {
	fmt.Fprintln(os.Stderr, "usage: opengrc-agent <inventory|check|enroll|renew|once|run|version> [--config path]")
}

func defaultConfig() string {
	if p := os.Getenv("OPENGRC_AGENT_CONFIG"); p != "" {
		return p
	}
	return "agent.json"
}

func parseConfig(args []string) (string, *flag.FlagSet) {
	fs := flag.NewFlagSet("opengrc-agent", flag.ContinueOnError)
	path := fs.String("config", defaultConfig(), "path to agent config JSON")
	_ = fs.Parse(args)
	return *path, fs
}

func runLocal(args []string, mode string) {
	path, _ := parseConfig(args)
	cfg, err := agent.LoadConfig(path)
	if err != nil {
		fatal(err)
	}
	ctx := context.Background()
	result, err := agent.RunOnce(ctx, cfg, agent.RunOptions{Push: false, Policy: mode == "check"})
	if err != nil {
		fatal(err)
	}
	if mode == "inventory" {
		output, err := json.MarshalIndent(result.Inventory, "", "  ")
		if err != nil {
			fatal(err)
		}
		fmt.Println(string(output))
		return
	}
	if result.Compliance == nil {
		fatal(fmt.Errorf("policy_file is required for check"))
	}
	output, err := json.MarshalIndent(result.Compliance, "", "  ")
	if err != nil {
		fatal(err)
	}
	fmt.Println(string(output))
}

func runEnroll(args []string) {
	path, _ := parseConfig(args)
	cfg, err := agent.LoadConfig(path)
	if err != nil {
		fatal(err)
	}
	ctx := context.Background()
	creds, credPath, err := agent.Enroll(ctx, cfg)
	if err != nil {
		fatal(err)
	}
	fmt.Printf("enrolled device_id=%d client_id=%s asset=%s alg=%s expires_at=%s credentials=%s\n",
		creds.DeviceID, creds.ClientID, creds.AssetIdentifier, creds.Alg, creds.ExpiresAt, credPath)
}

func runRenew(args []string) {
	path, _ := parseConfig(args)
	cfg, err := agent.LoadConfig(path)
	if err != nil {
		fatal(err)
	}
	if cfg.DeviceCredentials == nil {
		fatal(fmt.Errorf("device credentials are required for renewal"))
	}
	ctx := context.Background()
	if err := agent.RenewCredentials(ctx, &cfg); err != nil {
		fatal(err)
	}
	fmt.Printf("renewed device_id=%d client_id=%s asset=%s expires_at=%s credentials=%s\n",
		cfg.DeviceCredentials.DeviceID,
		cfg.DeviceCredentials.ClientID,
		cfg.DeviceCredentials.AssetIdentifier,
		cfg.DeviceCredentials.ExpiresAt,
		cfg.CredentialsPath(),
	)
}

func runOnce(args []string, loop bool) {
	path, _ := parseConfig(args)
	cfg, err := agent.LoadConfig(path)
	if err != nil {
		fatal(err)
	}
	if err := cfg.ValidateForPush(); err != nil {
		fatal(err)
	}
	ctx := context.Background()
	if err := agent.EnsureCredentialFresh(ctx, &cfg); err != nil {
		fatal(err)
	}
	result, err := agent.RunOnce(ctx, cfg, agent.RunOptions{Push: true, Policy: true, Updates: true})
	if err != nil {
		fatal(err)
	}
	agent.PrintSummary(result, true)
}

func runLoop(args []string) {
	path, _ := parseConfig(args)
	cfg, err := agent.LoadConfig(path)
	if err != nil {
		fatal(err)
	}
	if err := cfg.ValidateForPush(); err != nil {
		fatal(err)
	}
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()

	ticker := time.NewTicker(time.Duration(cfg.IntervalSeconds) * time.Second)
	defer ticker.Stop()

	for {
		if err := agent.EnsureCredentialFresh(ctx, &cfg); err != nil {
			fmt.Fprintf(os.Stderr, "credential renewal error: %v\n", err)
		}
		result, err := agent.RunOnce(ctx, cfg, agent.RunOptions{Push: true, Policy: true, Updates: true})
		if err != nil {
			fmt.Fprintf(os.Stderr, "run error: %v\n", err)
		} else {
			agent.PrintSummary(result, true)
		}
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
		}
	}
}

func fatal(err error) {
	fmt.Fprintln(os.Stderr, "error:", err)
	os.Exit(1)
}

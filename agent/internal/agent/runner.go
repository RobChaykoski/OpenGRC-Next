package agent

import (
	"context"
	"errors"
	"fmt"
	"os"
)

type RunOptions struct {
	Push    bool
	Policy  bool
	Updates bool
}

type RunResult struct {
	Inventory  SoftwareInventory
	Patch      PatchStatus
	Compliance *ComplianceReport
	Pushed     []string
	UpdateJobs *UpdateRunResult
}

func RunOnce(ctx context.Context, cfg Config, opts RunOptions) (RunResult, error) {
	result := RunResult{}
	result.Inventory = CollectSoftwareInventory(ctx)
	result.Patch = CollectPatchStatus(ctx)

	inventoryErrors := append([]string{}, result.Inventory.Errors...)
	inventoryErrors = append(inventoryErrors, result.Patch.Errors...)

	if opts.Policy {
		var policy Policy
		var sha string
		var err error
		if cfg.PolicyFile != "" {
			policy, sha, err = LoadPolicyBundle(cfg.PolicyFile, cfg.PolicyPublicKey, cfg.AllowUnsignedPolicy)
		} else if cfg.ServerURL != "" && cfg.Token != "" {
			var raw []byte
			raw, err = FetchPolicyBundle(ctx, cfg.ServerURL, cfg.Token, nil)
			if err == nil {
				policy, sha, err = ParsePolicyBundle(raw, cfg.PolicyPublicKey, cfg.AllowUnsignedPolicy)
			}
		} else {
			err = errors.New("policy_file or server_url/token is required for compliance checks")
		}
		if err != nil {
			return result, err
		}
		report := EvaluatePolicy(policy, sha, result.Inventory.Host, result.Inventory.Inventory.Software, result.Patch.Updates, inventoryErrors)
		result.Compliance = &report
	}

	if !opts.Push {
		return result, nil
	}

	if err := cfg.ValidateForPush(); err != nil {
		return result, err
	}
	client := NewEvidenceClient(cfg.ServerURL, cfg.Token, cfg.Timeout())
	asset := cfg.AssetIdentifier
	host := NormalizeHostname(result.Inventory.Host.Hostname)

	if _, err := client.Push(ctx, "software-inventory", "endpoint-inventory:"+host, asset, result.Inventory, result.Inventory.GeneratedAt); err != nil {
		return result, err
	}
	result.Pushed = append(result.Pushed, "software-inventory")

	if _, err := client.Push(ctx, "endpoint-patch-status", "endpoint-patch-status:"+host, asset, result.Patch, result.Patch.GeneratedAt); err != nil {
		return result, err
	}
	result.Pushed = append(result.Pushed, "endpoint-patch-status")

	if result.Compliance != nil {
		if _, err := client.Push(ctx, "endpoint-compliance", "endpoint-compliance:"+host, asset, result.Compliance, result.Compliance.GeneratedAt); err != nil {
			return result, err
		}
		result.Pushed = append(result.Pushed, "endpoint-compliance")
	}

	if opts.Updates {
		updateResult, err := ProcessUpdateJobs(ctx, cfg)
		result.UpdateJobs = &updateResult
		if err != nil {
			return result, err
		}
	}

	return result, nil
}

func PrintSummary(result RunResult, push bool) {
	fmt.Printf("host=%s os=%s/%s software=%d updates=%d security=%d rebootRequired=%v\n",
		result.Inventory.Host.Hostname,
		result.Inventory.Host.OS,
		result.Inventory.Host.OSVersion,
		result.Inventory.Inventory.SoftwareCount,
		result.Patch.Updates.Total,
		result.Patch.Updates.Security,
		result.Patch.Updates.RebootRequired,
	)
	if result.Compliance != nil {
		fmt.Printf("policy=%s verdict=%s checks=%d passed=%d failed=%d unknown=%d\n",
			result.Compliance.PolicyVersion,
			result.Compliance.Verdict,
			result.Compliance.Checks.Total,
			result.Compliance.Checks.Passed,
			result.Compliance.Checks.Failed,
			result.Compliance.Checks.Unknown,
		)
	}
	if push {
		fmt.Printf("pushed=%v\n", result.Pushed)
	}
	if result.UpdateJobs != nil {
		fmt.Printf("update_jobs considered=%d claimed=%d succeeded=%d failed=%d\n",
			result.UpdateJobs.Considered,
			result.UpdateJobs.Claimed,
			result.UpdateJobs.Succeeded,
			result.UpdateJobs.Failed,
		)
	}
	if len(result.Inventory.Errors) > 0 {
		fmt.Fprintf(os.Stderr, "inventory errors: %v\n", result.Inventory.Errors)
	}
	if len(result.Patch.Errors) > 0 {
		fmt.Fprintf(os.Stderr, "patch errors: %v\n", result.Patch.Errors)
	}
}

# Endpoint management agent

The first-party agent lives in `agent/` (Go). Scope: **updates, patch policies,
software inventory, software/configuration compliance and evidence**. Remote
support (desktop, terminal, file browser) and ZTNA are out of scope and stay
separate. See ADR 0076.

## Phase 1 contract (implemented in scaffold)

- Binary: `agent/cmd/opengrc-agent` -> `opengrc-agent` (Windows `.exe`).
- Config JSON:
  - `server_url` (HTTPS; loopback HTTP allowed for tests)
  - `token` (scoped OpenGRC API token, `evidence.write`; or env `OPENGRC_AGENT_TOKEN`)
  - `policy_file` and `policy_public_key` (base64 Ed25519; unsigned policy is
    refused unless `allow_unsigned_policy` is explicitly true in a lab). If
    `policy_file` is omitted, the agent fetches the latest signed bundle from
    `GET /api/v1/agent/policy` with its token.
  - `interval_seconds` (default 3600)
  - `asset_identifier` (defaults to hostname)
- Commands: `inventory`, `check`, `once`, `run`, `version`.
- Evidence POSTs to OpenGRC `POST /api/v1/evidence` with:
  - `evidenceType`: `software-inventory`, `endpoint-compliance`, or
    `endpoint-patch-status`
  - `id`: `endpoint-inventory:<host>`, `endpoint-compliance:<host>`,
    `endpoint-patch-status:<host>`
  - `sha256`: SHA-256 of canonical evidence JSON (sorted keys, unescaped
    slashes/Unicode)
  - `capturedAt`: UTC RFC3339
  - `assetIdentifier`: hostname
  - `evidence`: the metadata-only payload below
- The API token's client ID binds the source name; source names are
  `Endpoint software inventory: <client>`, `Endpoint compliance: <client>`,
  `Endpoint patch status: <client>`.

## Evidence payloads

### `software-inventory`

```json
{
  "schema": "opengrc.software-inventory/v1",
  "generatedAt": "2026-12-30T12:00:00Z",
  "verdict": "passed",
  "host": {"hostname": "test-laptop", "os": "windows", "osVersion": "10.0.26100", "arch": "amd64"},
  "inventory": {
    "collectionStatus": "ok",
    "softwareCount": 1,
    "truncated": false,
    "software": [{"name": "7-Zip", "version": "24.08", "publisher": "Igor Pavlov", "source": "windows-uninstall"}]
  },
  "errors": []
}
```

### `endpoint-compliance`

```json
{
  "schema": "opengrc.endpoint-compliance/v1",
  "generatedAt": "2026-12-30T12:00:00Z",
  "policyVersion": "2026-12-30.1",
  "policySha256": "...",
  "verdict": "passed",
  "checks": {
    "total": 1, "passed": 1, "failed": 0, "unknown": 0,
    "results": [{"id": "sw-required-7zip", "title": "7-Zip installed", "type": "software_required", "status": "passed", "expected": "7-Zip", "actual": "7-Zip 24.08"}]
  },
  "errors": []
}
```

### `endpoint-patch-status`

```json
{
  "schema": "opengrc.endpoint-patch-status/v1",
  "generatedAt": "2026-12-30T12:00:00Z",
  "verdict": "passed",
  "updates": {"total": 0, "security": 0, "critical": 0, "rebootRequired": false, "pending": []},
  "errors": []
}
```

### Policy bundle

```json
{"schema":"opengrc.policy-bundle/v1","payload":"<base64 raw JSON>","signature":"<base64 Ed25519(signature over decoded payload bytes)>"}
```

The decoded payload is `{ "version": "...", "issued_at": "...", "checks": [...] }`.
## Publishing policy bundles

Generate an Ed25519 signing key (private seed stays in a protected file; only
the public key goes to agents):

```bash
php artisan opengrc:agent:policy:keygen --out=/root/.secrets/endpoint-policy.key
```

Write the policy payload JSON with `version`, `issued_at`, and `checks`, then
sign and publish it (use `--policy-version` to override the payload version):

```bash
php artisan opengrc:agent:policy:publish /path/to/policy.json \
  --private-key=/root/.secrets/endpoint-policy.key
```

`GET /api/v1/agent/policy` returns the latest envelope with an `ETag` and
`X-OpenGRC-Policy-Version`, using the same scoped `evidence.write` token as
evidence ingestion. Publish a new version to update agents; agents verify the
signature with `policy_public_key` before applying it.

Supported check types in the scaffold: `software_required`, `software_forbidden`,
`os_version_min`. Checks use `id`, `type`, optional `name`, `min_version`,
`max_version`, `value`, `severity`, `description`. Unknown check types fail the
policy load rather than silently passing.

## Metadata collection policy

The agent is built to collect **as much operational metadata as is useful for
decisions, without collecting PII or sensitive content**. Metadata is
classified per field; the server validates evidence shapes and rejects or
strips disallowed fields. Collection is limited to organisation-managed
endpoints and the approved profile.

### Allowed operational metadata

- **Host and asset:** hostname, asset tag, OS name/version/build/architecture,
  kernel, uptime, boot time, device model/CPU/memory/disk capacity and health,
  encryption state (BitLocker/FileVault/LUKS), domain/management state.
- **Software and packages:** installed application/package names, versions,
  publishers, install source; package counts; pending updates with KB/package
  IDs, severity and reboot requirement; installed hotfixes; winget/app IDs.
- **Security posture:** policy check results and failed check IDs, firewall and
  antivirus/EDR product names and enabled state, agent health and versions,
  certificate metadata (subject/issuer/expiry/fingerprint), backup agent and
  last-backup status, patch-policy assignment and maintenance window.
- **Operational state:** service and process **names**/status/counts, listening
  port and protocol summaries, network interface names/types/address families,
  container/image names and counts, performance counters, error/event counts,
  update job results (installed/failed IDs, exit status, reboot required).
- **GRC context:** policy version and SHA-256, software-compliance results,
  finding counts, evidence age/freshness, asset ownership and criticality.

### Excluded by default (do not collect or store)

- File contents, document text, file names/paths, screenshots, clipboard,
  keystrokes, camera/microphone, browser history/URLs, email/message content.
- Usernames, email addresses, employee/customer identifiers, contact details,
  personal device data, precise location, biometrics.
- Secrets and credentials: passwords, tokens, private keys, environment
  variables, command-line arguments, registry secret values, raw DLP matches.
- Raw logs, packet captures, payloads, source code, database rows or process
  command lines. Application names and service names are allowed; argument
  values are not.

Potentially identifying asset keys (serial number, MAC address, static IP) are
treated as **internal asset metadata**, not public or AI-safe context. They are
available to authorised asset/security roles, not exported in aggregate reports
or sent to external AI providers by default.

### Schema and enforcement

- Evidence payloads use explicit versioned schemas and fixed field names, not a
  free-form bag. Each field has a classification (`public`, `internal`,
  `restricted`) and a retention/visibility rule.
- Agents enforce a per-profile collector allowlist, cap list sizes (for example
  5,000 software items) and send counts plus rows only when the policy enables
  the category.
- OpenGRC validates the payload shape and size, stores metadata-only evidence,
  never accepts raw content or secrets, and applies the same role/ABAC rules as
  other evidence: privacy and audit roles see aggregates/metadata according to
  their group; external AI prompts use bounded aggregates and never raw rows.
- A field not on the allowlist requires an explicit schema change, security and
  privacy review, and a test. The default is deny.

## Update jobs

The agent's `once` and `run` commands also process approved update jobs:

1. `GET /api/v1/agent/update-jobs?asset_identifier=<asset>` lists approved jobs
   for the agent's client/asset whose maintenance window is open.
2. For each claimable job, the agent re-checks the maintenance window locally,
   then calls `POST /api/v1/agent/update-jobs/{job}/claim`.
3. It applies only the structured identifiers returned by the server:
   - `windows_update`: each value must be an update GUID; Windows Update COM
     installs exactly those updates.
   - `winget`: each value must be an exact package id; `winget upgrade --id ...
     --exact --silent` is invoked with an argument array (no shell).
4. It reports metadata only to `POST /api/v1/agent/update-jobs/{job}/result`:
   `success`, `installed` ids, `failed` ids, `reboot_required`, and a bounded
   error string. Command output, paths and tokens are never reported.
5. The agent **never reboots**. A required reboot is reported for separate
   approval/handling.

Invalid kinds or identifiers fail closed, a 409 claim conflict skips the job,
and non-Windows builds report update application as unsupported rather than
pretending success. Update identifiers are validated on both server and agent.

## Security rules

- No arbitrary shell/script execution, no inbound port, no remote support.
- Fixed, allowlisted OS adapters only; logs and evidence carry no secrets or
  user documents.
- Policy and update identifiers are structured data; a future update job API
  must require OpenGRC approval before dispatch.
- Credentials are stored in the OS keystore or a mode-0600 file; rotation is
  required. Pilot builds are unsigned; code signing/notarization is a release
  gate before broad rollout.

## Next phases

1. Device-bound hybrid (Ed25519 + ML-DSA-65) credentials with enrollment,
   proof-of-possession renewal and immediate theft/compromise revocation.
2. Linux (apt/dnf) and macOS (softwareupdate/brew) update adapters and packages.
4. Cross-platform CI builds, SBOM, MSI/deb/rpm/pkg packaging and signing.

See `docs/decisions/0077-endpoint-authorization-and-pqc-credentials.md` for the
device credential and authorization model.

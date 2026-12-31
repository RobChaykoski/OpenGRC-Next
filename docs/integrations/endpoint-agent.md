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

1. OpenGRC policy registry + signed bundle endpoint and update-job approval API.
2. Windows Update/winget structured update apply, maintenance window, reboot
   control and result evidence.
3. Linux (apt/dnf) and macOS (softwareupdate/brew) adapters and packages.
4. Cross-platform CI builds, SBOM, MSI/deb/rpm/pkg packaging and signing.

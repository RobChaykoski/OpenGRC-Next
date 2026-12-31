# Endpoint management agent

The first-party agent lives in `agent/` (Go). Scope: **updates, patch policies,
software inventory, software/configuration compliance and evidence**. Remote
support (desktop, terminal, file browser) and ZTNA are out of scope and stay
separate. See ADR 0076.

## Agent contract

- Binary: `agent/cmd/opengrc-agent` -> `opengrc-agent` (Windows `.exe`).
- Config JSON:
  - `server_url` (HTTPS; loopback HTTP allowed for tests)
  - `device_credentials_file` (optional; defaults to
    `device-credentials.json` next to the config file). Stores the device id,
    pinned hybrid key seeds and the short-lived access token. On Windows the
    file is protected with current-user DPAPI; on Unix it must be mode `0600`.
  - `enrollment_token` only for the first `enroll` command (or env
    `OPENGRC_ENROLLMENT_TOKEN`). It is single-use, bound to client + asset and
    expires in 15 minutes.
  - `policy_file` and `policy_public_key` (base64 Ed25519; unsigned policy is
    refused unless `allow_unsigned_policy` is explicitly true in a lab). If
    `policy_file` is omitted, the agent fetches the latest signed bundle from
    `GET /api/v1/agent/policy` with its device credential.
  - `interval_seconds` (default 3600)
  - `asset_identifier` (defaults to hostname; after enrollment the bound asset
    from the credentials file wins)
- Legacy shared `token` / `OPENGRC_AGENT_TOKEN` values are **not accepted** on
  agent routes. Scoped `evidence.write` Sanctum tokens remain valid for other
  providers on `POST /api/v1/evidence` (ODE, Wazuh, PatchMon, etc.).
- Commands: `inventory`, `check`, `enroll`, `renew`, `once`, `run`, `version`.
- Evidence POSTs to OpenGRC `POST /api/v1/agent/evidence` with the device
  credential and:
  - `evidenceType`: `software-inventory`, `endpoint-compliance`, or
    `endpoint-patch-status` only
  - `id`: `endpoint-inventory:<host>`, `endpoint-compliance:<host>`,
    `endpoint-patch-status:<host>`
  - `sha256`: SHA-256 of canonical evidence JSON (sorted keys, unescaped
    slashes/Unicode)
  - `capturedAt`: UTC RFC3339
  - `assetIdentifier`: must match the device's bound asset (or is filled from it)
  - `evidence`: the metadata-only payload below
- The device credential's client ID binds the source name; source names are
  `Endpoint software inventory: <client>`, `Endpoint compliance: <client>`,
  `Endpoint patch status: <client>`.

## Device enrollment and credential lifecycle

Implemented per ADR 0077:

1. An operator with `endpoint.device.enroll` capability calls
   `POST /api/v1/endpoint-devices/enrollment-tokens` with `client_id` and
   `asset_identifier`. The single-use `ogr_enroll_…` token is shown once;
   only its HMAC-SHA-256 digest is stored. TTL is 15 minutes (max).
2. The agent generates an Ed25519 keypair and an ML-DSA-65 keypair locally and
   calls `POST /api/v1/agent/enroll` with the enrollment token, asset, host/OS
   metadata, algorithm `hybrid-ed25519-mldsa65-v1` and both public keys.
   Enrollment atomically consumes the token, revokes any prior active device
   for that client/asset (`replaced by re-enrollment`), pins the keys and issues
   the first opaque access token (`ogr_agent_…`, **24 h TTL**).
3. Access tokens are stored only as keyed HMAC-SHA-256 digests (pepper from
   `ENDPOINT_AGENT_TOKEN_PEPPER` or `APP_KEY`), are bound to one device and
   carry only `evidence.write`, `agent.policy.read`, `agent.update.read`,
   `agent.update.execute`, `agent.update.result` and
   `agent.credentials.renew`.
4. Before expiry (the agent renews when less than 6 h remain; operators can
   force a renewal with `opengrc-agent renew --config ...`), the agent calls
   `POST /api/v1/agent/credentials/challenge` with its current token, receives
   a one-time 5-minute nonce, signs
   `opengrc.agent.renew/v1\n<device_id>\n<nonce>` with **both** Ed25519 and
   ML-DSA-65, and calls `POST /api/v1/agent/credentials/renew`. The server
   verifies both signatures, consumes the nonce atomically, revokes the old
   credential and issues a new 24 h token. A stolen bearer token alone cannot
   renew without the device private keys.
5. An operator with `endpoint.device.revoke` capability calls
   `POST /api/v1/endpoint-devices/{device}/revoke` with a reason. The device
   and all its credentials are revoked immediately and open update jobs for
   that client/asset are cancelled; re-enrollment requires a fresh one-time
   token and new device id/keys. `GET /api/v1/endpoint-devices` lists device
   metadata (no key material or token hashes).

The ML-DSA-65 verifier uses PHP OpenSSL when it supports ML-DSA (3.5+), and
otherwise the stdlib-only Go helper `agent/cmd/opengrc-pqverify` built into the
container image. Invalid/unavailable verification fails closed.

### Authorization groups

Base roles remain the coarse gate (ADR 0007). Authentik groups map only through
the allowlist in `config/endpoint_agent.php` into endpoint capabilities
(`job_functions` on the user); arbitrary IdP groups never grant access.
`client_scope` restricts users in `swocts-service-owners` (or any user with an
explicit scope) to their listed clients. Approval/rejection enforces separation
of duties: the requester cannot approve their own job, and a viewer cannot use
write capabilities even if placed in a write group.
- Privileged approvals/rejections require a fresh MFA verification
  (`users.mfa_verified_at` within 15 minutes, updated when the two-factor
  session is established). Administrator CLI commands are the server-shell
  break-glass channel and record `decided_by`/`decided_at`.
- Authentik's default OIDC `profile` scope emits the `groups` claim; all
  allowlisted `swocts-*` groups are created live, with administrator membership
  in `swocts-grc-admins`.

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
`X-OpenGRC-Policy-Version`. It requires a device credential with the
`agent.policy.read` ability. Publish a new version to update agents; agents
verify the signature with `policy_public_key` before applying it.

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

The agent's `once` and `run` commands also process approved update jobs (and
`renew` forces a device-credential rotation with proof of possession):

1. `GET /api/v1/agent/update-jobs?asset_identifier=<asset>` lists approved jobs
   for the agent's client/asset whose maintenance window is open.
2. For each claimable job, the agent re-checks the maintenance window locally,
   then calls `POST /api/v1/agent/update-jobs/{job}/claim`.
3. It applies only the structured identifiers returned by the server:
   - `windows_update`: each value must be an update GUID; Windows Update COM
     installs exactly those updates.
   - `winget`: each value must be an exact package id; `winget upgrade --id ...
     --exact --silent` is invoked with an argument array (no shell).
   - `apt`: each value must be an exact Debian package name (`[a-z0-9][a-z0-9+.-]*`);
     `apt-get install --only-upgrade -y --no-install-recommends <package>` runs
     with `DEBIAN_FRONTEND=noninteractive`; reboot flag comes from
     `/var/run/reboot-required` or `/run/reboot-required`.
   - `dnf`: each value must be an exact package name
     (`[A-Za-z0-9][A-Za-z0-9._+-]*`); `dnf upgrade -y <package>` runs directly
     with an argument array.
   - `brew`: each value must be an exact formula name
     (`[A-Za-z0-9][A-Za-z0-9._+@/-]*`); `brew upgrade --formula <formula>` runs
     with `HOMEBREW_NO_AUTO_UPDATE=1` and `HOMEBREW_NO_INSTALL_CLEANUP=1`.
   - `softwareupdate`: each value must be an exact update label
     (`[A-Za-z0-9][A-Za-z0-9 ._+()-]*`); `softwareupdate -i <label>` runs
     directly.
4. It reports metadata only to `POST /api/v1/agent/update-jobs/{job}/result`:
   `success`, `installed` ids, `failed` ids, `reboot_required`, and a bounded
   error string. Command output, paths and tokens are never reported.
5. The agent **never reboots**. A required reboot is reported for separate
   approval/handling.

Invalid kinds or identifiers fail closed on both server and agent, a 409 claim
conflict skips the job, and a kind not supported on the running OS (for example
`apt` on Windows or `winget` on Linux) fails every identifier without running
anything. Package-manager commands are invoked as exact argument arrays; no
shell is used and identifiers must start with an alphanumeric character so they
cannot be parsed as options.

### Operator CLI

Human operators can use Artisan commands instead of hand-crafting API calls:

```bash
php artisan opengrc:endpoint:enroll-token --client=endpoint-test --asset=rtx --actor=admin@example.com
php artisan opengrc:endpoint:devices
php artisan opengrc:endpoint:device:revoke 1 --reason="stolen laptop" --actor=admin@example.com
php artisan opengrc:endpoint:update-job:request --client=endpoint-test --asset=rtx \
  --kind=winget --id=7zip.7zip --reason="security update" --actor=editor@example.com
php artisan opengrc:endpoint:update-job:list --status=pending_approval
php artisan opengrc:endpoint:update-job:approve 1 --actor=admin@example.com
php artisan opengrc:endpoint:update-job:reject 1 --reason="outside window" --actor=admin@example.com
php artisan opengrc:endpoint:policy:list
```

The enrollment token is printed once. Approval/rejection still enforces the
capability allowlist, client scope and separation of duties.

## Security rules

- Minimal attack surface: stdlib-only Go binary, outbound HTTPS only, no
  inbound listener, no remote support, no plugin/loading path and no kernel
  driver/eBPF/ETW/behaviour-analytics code. Policy bundles are capped at 4 MiB
  (local and fetched) and fixed command output is capped at 8 MiB. Windows
  Update uses PowerShell from `%SystemRoot%` with `-NoProfile -NonInteractive`
  (no `-ExecutionPolicy Bypass`); update identifiers remain structured argument
  arrays, never shell input.
- Tool binaries (`apt-get`, `dnf`, `brew`, `softwareupdate`, `dpkg-query`,
  `rpm`, `system_profiler`, `sw_vers`) resolve from fixed system paths or a
  PATH entry only when the resolved regular file and its parent directory are
  not group/world-writable and the owner is root or the current service user.
  Agent HTTP clients reject redirects and enforce TLS 1.2+; config JSON rejects
  unknown fields.
- No arbitrary shell/script execution, no inbound port, no remote support.
- Fixed, allowlisted OS adapters only; logs and evidence carry no secrets or
  user documents.
- Policy and update identifiers are structured data; update jobs require
  OpenGRC approval before dispatch.
- Credentials are device-bound, opaque 256-bit values with a 24 h TTL, stored
  as keyed hashes server-side and in DPAPI (Windows) or mode-0600 files
  (Unix) client-side; no shared long-lived agent token is accepted. Device
  private keys are Ed25519 + ML-DSA-65; renewal requires both proofs of
  possession. Compromise/theft uses immediate device revocation. Pilot builds
  are unsigned; code signing/notarization is a release gate before broad
  rollout. Hardware-backed keystores (TPM/Secure Enclave) are the production
  target beyond the DPAPI/mode-0600 pilot storage.

## Deployment hardening checklist

- Install the binary under an administrator/root-owned directory that the
  service user and ordinary users cannot modify; keep `agent.json` and
  `device-credentials.json` mode `600`/DPAPI-protected. Remove
  `enrollment_token` from `agent.json` after enrollment and use `renew` before
  expiry; revoke a lost device immediately.
- Run `once` only from the OS scheduler/service with the minimum account that
  can apply updates (updates need elevation; avoid granting broad interactive
  rights to the agent account). Prefer splitting a future privileged updater
  helper from the unprivileged evidence process.
- On Linux use a dedicated systemd unit in `/etc/systemd/system` with
  `NoNewPrivileges=yes`, `PrivateTmp=yes`, `ProtectHome=yes` and only the
  package-manager paths it actually needs writable; keep config/credentials
  under `/etc/opengrc` root-owned. On Windows restrict the install/config
  directory ACL to `SYSTEM` and `Administrators`, use built-in service
  isolation and no interactive logon. On macOS use a root-owned LaunchDaemon
  plist and `chmod 600` credentials.
- Firewall egress allowlist the agent to the OpenGRC host and the OS
  package/update sources only; no inbound rules are needed.
- Do not add a local web server, plugin loader, shell interpreter, remote
  support, kernel driver/eBPF/ETW sensor or behaviour analytics to this agent;
  those belong in the separate open detection stack.

## Next phases

1. Package and service installation for Linux (apt/dnf) and macOS
   (softwareupdate/brew); the structured update adapters are implemented and
   covered by Go/server tests, but the agent still runs as a CLI/scaffold.
2. Cross-platform CI builds, SBOM and the unsigned pilot release manifest are
   in `.github/workflows/agent.yml` and `agent/scripts/build-release.sh`
   (CycloneDX 1.5 SBOM, SHA-256 manifest, six OS/arch targets); MSI/deb/rpm/pkg
   packaging and production signing remain.
3. Hardware-backed device key storage (TPM/Secure Enclave), code-signing
   certificates and hybrid TLS verification at the ingress.

See `docs/decisions/0077-endpoint-authorization-and-pqc-credentials.md` for the
device credential and authorization model.

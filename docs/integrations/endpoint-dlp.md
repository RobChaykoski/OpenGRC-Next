# Endpoint DLP evidence

Endpoint pre-movement recognition runs in **OpenDiscoveryEngine (ODE)**. OpenGRC
holds the DLP policy, control mapping, approval and evidence; it never receives
raw endpoint content, match previews or secret values.

## Flow

1. An endpoint agent calls ODE `POST /api/v1/agent/pre-movement` before a data
   movement with an `X-Agent-Key` token carrying `pre_movement:inspect`.
2. ODE returns `allow`, `warn` or `block` and stores metadata only (decision,
   channel, detector names/categories, content SHA-256). The Windows test agent
   and Python reference CLI fail closed on error with exit code 3.
3. An admin/compliance-manager user queues an aggregate summary with
   `POST /api/v1/integration-events/pre-movement` in ODE. The outbox dispatches
   it to OpenGRC `POST /api/v1/evidence` as `evidenceType: endpoint-dlp`; every
   check still stays in ODE, only the count summary leaves the endpoint service.

## Evidence payload

```json
{
  "id": "endpoint-dlp-audit",
  "sha256": "<sha256 of canonical evidence object>",
  "evidenceType": "endpoint-dlp",
  "capturedAt": "2026-12-30T03:20:00Z",
  "controlIdentifier": "SC-7",
  "evidence": {
    "schema": "endpoint-dlp/v1",
    "generatedAt": "2026-12-30T03:20:00Z",
    "verdict": "passed",
    "checks": {"total": 12, "allow": 8, "warn": 2, "block": 2, "matches": 4},
    "lastCheckAt": "2026-12-30T03:19:00Z",
    "errors": []
  }
}
```

No filename, destination, content, detector match value, content hash or raw
identifier appears in the summary. `verdict=passed` means at least one
pre-movement check was recorded; the validation rule on control **SC-7**
requires a passed verdict, `checks.total > 0`, `checks.block >= 0`, a
`lastCheckAt` value and fresh evidence (≤1 day). Zero checks stays a visible
deployment gap (failed validation) rather than a false pass.

OpenGRC source names are `Endpoint DLP: <client>`. The policy record is
`DP-001` (endpoint pre-movement, block restricted, warn confidential) and the
implementation is `IMP-ENDPOINT-DLP`, linked to SC-7.

## Windows test laptop client

The Windows endpoint client is in the OpenDiscoveryEngine repository at
`service/scripts/windows/endpoint_client.cs` with build and install scripts and
the runbook in `docs/architecture/windows-endpoint-client.md` (ODE repo). It is
a single .NET Framework 4.x executable built with the in-box `csc.exe`:

- `check` preserves the fail-closed pre-movement contract (allow/warn exit 0,
  block exit 2, fail-closed exit 3);
- `scan` walks configured user folders with persistent SHA-256-keyed
  fingerprint caching, extension/size/binary filters, bounded concurrency and
  rate limiting;
- `watch` adds low-priority FileSystemWatcher events, debounce, periodic
  reconciliation, removable-drive (USB) monitoring and optional clipboard
  monitoring;
- `set-token` stores the agent token with Windows DPAPI; `status --json`
  reports metadata-only counters and cache statistics.

The local verification on 30 December 2026 against a SQLite-backed ODE API
(protocol 1) passed: clean/blocked/warn/fail-closed checks, 4-file scan,
rescan cache hits, watcher file events, clipboard block, and an idempotent
`endpoint-dlp.summary` event containing no filename or raw values.

The client is installed per-user on the RTX Windows test host
(`%LOCALAPPDATA%\OpenGRC\EndpointClient`, HKCU Run startup) and watch mode is
running. The production API is deployed on VM 1088 behind NPM at
`https://discovery.swocts.com` with internal split-DNS
`discovery.swocts.com -> 172.16.16.11`; live ODE has accepted endpoint checks
tied to the `Windows Test Laptop` asset. A daily summary cron on VM 1088
(`endpoint-dlp-summary.py`, 16:35 UTC) queues and dispatches the metadata-only
summary; on 30 December 2026 OpenGRC received evidence **2181** with **247
checks** (233 allow, 7 warn, 7 block) and SC-7 rule 39 validated **Effective**.
Endpoint management is limited to updates, patching, software inventory and
compliance evidence; remote support is deliberately out of scope. See
[endpoint-management.md](endpoint-management.md) for the Wazuh and PatchMon
onboarding model. See the ODE runbook for remaining deployment and 7-day
agent-token renewal steps.

## Local verification

```bash
cd service
pytest -q
# queue the aggregate summary from an admin token:
curl -X POST http://localhost:8081/api/v1/integration-events/pre-movement \
  -H "Authorization: Bearer <admin-jwt>"
```

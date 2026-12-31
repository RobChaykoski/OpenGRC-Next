# 0076 - First-party endpoint management agent; no remote support

Status: accepted
Date: 2026-12-30

## Context

OpenGRC records controls, policies, risks and evidence. Endpoint management
needs to cover updates, patch policies, software inventory and software/configuration
compliance without depending on a full RMM suite or its Premium tier. Remote
support (desktop, terminal, file browser) and ZTNA are separate concerns and
must not be bundled into the management agent.

Existing tools (PatchMon, Wazuh SCA/Syscollector, ODE endpoint DLP) provide
interim coverage, but a first-party agent is required so the organisation can
build and ship its own signed agent per OS and keep one evidence contract.

## Decision

1. **One Go module at `agent/` builds one native binary per OS.** Windows
   service package comes first, then Linux (systemd/deb/rpm), then macOS
   (launchd/pkg). OS-specific code is isolated behind build tags; shared policy,
   canonical JSON, evidence, and compliance logic is platform-independent.
2. **Outbound-only HTTPS.** The agent polls/pushes to OpenGRC; it opens no
   inbound listener. Per-device API credentials are scoped to `evidence.write`
   and stored using OS protection (DPAPI, Keychain, or mode `0600`); plaintext
   secrets are never logged.
3. **Scope is limited to:** software/hotfix inventory, software and configuration
   compliance checks, signed policy bundle evaluation, pending update discovery,
   and applying only server-approved structured update jobs with maintenance
   windows and audit evidence. **No remote desktop, terminal, file browser,
   arbitrary script execution, or policy auto-remediation** is in scope.
4. **Signed policy bundles fail closed.** A bundle is an Ed25519-signed,
   versioned, base64 payload; the agent pins the public key in its config. An
   invalid signature or unknown check type does not replace the last accepted
   policy.
5. **Evidence contract lives in OpenGRC.** The agent pushes canonical JSON +
   SHA-256 snapshots to `POST /api/v1/evidence` using explicit new types:
   `software-inventory`, `endpoint-compliance`, `endpoint-patch-status`.
   OpenGRC remains the validation and finding authority; evidence records are
   append-only and metadata-only (no file contents, secrets, or user documents).
6. **Updates are structured jobs, never shell commands.** Update adapters are
   fixed per OS/package manager (Windows Update/winget first; apt/dnf later;
   softwareupdate/brew on macOS). A job records the requested update identifiers,
   who approved it, the maintenance window and the result. The agent refuses
   unapproved identifiers. No remote support or ZTNA code is included.
7. **PatchMon and Wazuh are interim/optional.** Their evidence remains valid, but
   the first-party agent's evidence types are distinct so rules and findings do
   not collide during the pilot. The Fleet integration is retired in ADR
   context and migration `2026_12_30_090000`.

## Consequences

- OpenGRC gains a privileged endpoint surface; every change requires the security
  loop: signed policy/update inputs, allowlisted updaters, least-privilege
  service, negative tests, no raw secrets in logs/evidence, and audit trail.
- New evidence types and validation rule packs (`endpoint-software-inventory` on
  CM-8, `endpoint-compliance` on CM-6, `endpoint-patch-status` on SI-2) create
  `Unknown` validations until the agent is deployed; this is an honest coverage
  gap, not a false pass.
- Signing/notarization (Authenticode, Apple Developer ID) is a release
  prerequisite for broad production rollout; unsigned pilot builds must be
  distributed and hashed deliberately.
- Remote support and ZTNA stay separate decisions and deployments.

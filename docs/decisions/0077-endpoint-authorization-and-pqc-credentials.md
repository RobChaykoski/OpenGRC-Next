# 0077 - Endpoint authorization model and post-quantum credential lifecycle

Status: accepted (implemented 31 December 2026)
Date: 2026-12-31

## Context

The first-party endpoint agent needs to authenticate to OpenGRC, poll signed
policies, report evidence, and claim approved update jobs. The platform already
has three panel roles (admin, editor, viewer), platform access rules, an
access-governance policy/decision/grant model for runtime data access, and
OIDC SSO through Authentik. Endpoint management adds machine identities and
privileged actions that must not widen every human role.

Two risks drive this design:

1. **Authorization ambiguity.** "Editor" is too broad for endpoint updates, and
   "admin" must not silently approve their own changes. The model needs job
   functions, resource scope, context and separation of duties.
2. **Credential theft and future quantum risk.** A shared or long-lived bearer
   token can be replayed from a stolen laptop or a backup. Tokens must be
   short-lived, renew only with device proof of possession, be revocable
   immediately, and remain safe under a harvest-now-decrypt-later adversary.

## Decision

### 1. RBAC: base roles plus job-function groups

Keep OpenGRC's three base roles as the coarse CRUD gate. Add the following
job-function groups in Authentik, mapped by an allowlisted claim mapping to
OpenGRC endpoint capabilities. Authentik authenticates; OpenGRC remains the
authorization authority and records every decision. Do not trust arbitrary IdP
groups to grant privileged abilities without an approved mapping.

| Group (Authentik) | OpenGRC capability bundle | Separation rule |
|---|---|---|
| `swocts-grc-admins` | Platform settings, users, roles, token administration, evidence policy | MFA required; no routine break-glass use |
| `swocts-grc-managers` | Policies, controls, risks, evidence, mappings, findings remediation | Cannot approve their own update or checkout requests |
| `swocts-grc-auditors` | Read-only GRC plus audit/evidence export | No writes |
| `swocts-endpoint-operators` | Enroll devices, request update jobs, read inventory/patch/compliance | Cannot approve jobs |
| `swocts-change-approvers` | Approve/reject update jobs, reboot actions, policy publication review | Must be different person from requester; MFA fresh |
| `swocts-security-analysts` | Read telemetry/evidence, triage findings, validate controls | Cannot change policies or approve updates |
| `swocts-privacy-officers` | DLP policy/findings, privacy requests, classification | No raw content access; metadata/aggregates only |
| `swocts-service-owners` | Scoped request/read access for assigned sites/assets | Scope attribute required; no global reads |
| `swocts-break-glass` | Emergency administration, separate account | Hardware MFA, alerting, review after use; never routine |

Agents are a machine principal, not a human role. An agent credential carries
only `evidence.write`, `agent.policy.read`, `agent.update.read`,
`agent.update.execute` and `agent.update.result`, bound to one client and one
device. It can never approve, manage users, read another asset, or call human
admin endpoints.

### 2. ABAC attributes and PBAC evaluation

Every authorization request is evaluated from four attribute sets:

- **Subject:** user/device id, groups, role, tenant/client, site/asset scope,
  MFA assurance and freshness, account/device status, break-glass flag.
- **Resource:** client, site, asset group, asset criticality/classification,
  jurisdiction/data-residency tag, owner, credential/policy state.
- **Action:** read, write, approve, execute, export, administer; update kind and
  risk tier.
- **Environment:** time, maintenance window, network zone/ZTNA posture, change
  reference, incident/break-glass mode, requested purpose.

Policy-as-code (PBAC) rules are versioned, hashed, tested and reviewed. Evaluation
is deterministic and fails closed:

1. revoked/expired credential or inactive device -> deny;
2. explicit deny -> deny;
3. missing scope or wrong tenant/client/asset -> deny;
4. require separation of duties, MFA freshness and maintenance window;
5. role/permission and attribute conditions match -> allow;
6. no match -> deny.

Representative rules:

- `endpoint_operator` may create an update job only for an asset in scope and
  with a written reason; job starts `pending_approval`.
- A `change_approver` may approve only if they are not the requester, MFA was
  used within 15 minutes, their scope covers the asset's site/client, and the
  update kind/risk is within their limit. A reboot is a separate approval.
- `privacy_officer` sees DLP counts/classification metadata, never matched raw
  values or file content.
- An agent may push evidence only for its own `asset_identifier`; claim only an
  approved job for the same client/asset inside its maintenance window; post a
  result only for a job it claimed. Cross-asset/cross-client attempts return
  404/403 and are audited.
- Policy publication requires a change-approver approval and a signing key held
  offline; publishing and signing are separate duties.

This policy layer is separate from the existing data-access `AccessPolicy`
runtime (`docs/grc/access-governance.md`), but reuses its decision-record,
version/hash and expiry patterns. Policies are versioned and their hash is stored
with each decision.

### 3. Framework mapping (NIST CSF 2.0 and controls)

| NIST CSF 2.0 | Design element |
|---|---|
| Govern (GV.RR, GV.PO, GV.RM) | Group ownership, policy-as-code, separation of duties, review dates |
| Identify (ID.AM, ID.RA) | Client/site/asset attributes, asset criticality, device inventory |
| Protect (PR.AA, PR.DS, PR.PS) | Least privilege, MFA, PQC credentials, signed policies, encrypted storage |
| Detect (DE.CM, DE.AE) | Audited decisions, revocation/expiry, agent last-seen and policy-version checks |
| Respond (RS.MA, RS.AN, RS.MI) | Immediate credential/device revocation, job cancellation, incident record |
| Recover (RC.RP, RC.CO) | Re-enrollment, credential rotation, policy rollback and restore drills |

Relevant controls: NIST SP 800-53 Rev. 5 AC-2, AC-3, AC-5, AC-6, AC-17, IA-2,
IA-5, IA-8, SC-7, SC-8, SC-12, SC-13, AU-2, AU-12, CM-2, CM-6, SI-2, SI-4 and
CA-7; NIST SP 800-207 policy decision/enforcement separation; Canadian Centre
for Cyber Security ITSP.10.033 (current catalogue superseding ITSG-33 on
31 March 2026); NIST CSF 2.0 for the function view.

### 4. Credential classes and post-quantum protection

Use **crypto-agile, hybrid post-quantum** primitives. Do not claim FIPS
certification; track algorithm identifiers and key ids in the envelope so a
future migration does not require a flag day.

| Credential | Format and lifetime | Protection |
|---|---|---|
| Enrollment token | 256-bit random, single use, TTL <= 15 min, bound to client + asset | HMAC-SHA-256 hash with OpenBao-held pepper; atomically consumed |
| Agent access token | Opaque 256-bit random, TTL **24 h**, bound to client + device, narrow scopes | HMAC-SHA-256(SHA-384) hash at rest; never logged; shown once; constant-time comparison |
| Device identity key | ML-DSA-65 + Ed25519 hybrid keypair, rotated at re-enrollment/90 days | Private key in TPM/Secure Enclave where available, else DPAPI/Keychain/mode 0600; public key pinned to device record |
| Policy/update bundle signature | ML-DSA-65 + Ed25519 detached hybrid signature with `key_id` and `alg` | Private signing key offline/0600; agents verify both or fail closed |
| Human session/API token | OIDC + MFA session; scoped API tokens with expiry | Existing OpenGRC session encryption; admin API tokens short-lived and revocable |

Cryptography:

- **Key establishment/transport:** TLS 1.3 with hybrid `X25519MLKEM768`
  (FIPS 203 ML-KEM-768) at the ingress where supported; keep certificate
  signatures classical until PQC PKI is available, and document any fallback.
  The agent dials outbound only.
- **Signatures:** ML-DSA-65 (FIPS 204) + Ed25519 hybrid for device
  proof-of-possession and policy/update signatures. Go 1.27 provides
  `crypto/mldsa` and `crypto/mlkem`; verify server-side support before rollout.
- **Symmetric encryption:** AES-256-GCM for protected local state (quantum
  security margin ~128 bits); keys wrapped/managed through OS keystore or
  OpenBao, never derived from a token.
- **Hashing:** random bearer tokens need no password KDF; keyed HMAC-SHA-256/384
  with a server-side pepper prevents offline hash lookup from a database dump.

### 5. Enrollment, renewal, theft and revocation

Enrollment:

1. An operator creates a one-time enrollment token for a client/asset.
2. The agent generates its hybrid device keypair locally, stores the private key
   in the OS keystore, and calls enrollment over PQC-hybrid TLS with the
   enrollment token and public keys.
3. The server validates expiry/use/binding, creates/activates the device record,
   consumes the token in one transaction and issues the first 24 h access token.

Renewal:

1. The agent requests a short-lived server nonce with its current access token.
2. It signs the nonce with its pinned ML-DSA-65 + Ed25519 device key and calls
   `/api/v1/agent/credentials/renew` before expiry.
3. The server verifies signature, unrevoked/active device state and binding,
   issues a new access token and revokes the old one atomically. A stolen bearer
   token alone cannot renew without the device private key.

Theft/compromise:

- A `POST /api/v1/endpoint-devices/{device}/revoke` admin action marks the device
  revoked and all its credentials revoked immediately. Every API check reads
  revocation status server-side; short TTL is only the backstop.
- Approved/pending update jobs for that device are cancelled/marked for
  re-approval; the action is audited (actor, reason, device, time).
- Re-enrollment requires a new one-time token and returns a new device id/key;
  evidence history is retained append-only. Remote wipe/desktop is out of scope;
  ZTNA sessions are revoked in the separate ZNTA layer.
- Rotation, revocation and policy-version changes are logged as evidence and
  open findings if a device stays un-rotated beyond its window.

## Consequences

- Endpoint permissions become explicit, testable and auditable; no shared
  long-lived agent token is acceptable outside a lab.
- A stolen device credential has a bounded 24 h life and cannot be renewed
  without the device key; administrators can revoke immediately.
- The agent and server need crypto-agile envelope fields (`alg`, `key_id`,
  `signatures`) and a documented support check for ML-KEM/ML-DSA in the ingress
  and PHP verification path.
- OpenGRC needs new `endpoint_devices` and `endpoint_agent_credentials` tables,
  device-scoped middleware, revocation/renewal endpoints and policy tests before
  production use. Update-job creation/approval must use the separation and scope
  rules above.
- PQC is a migration path, not a marketing claim: record algorithm identifiers
  and keep a classical fallback documented until the deployment supports hybrid
  TLS and ML-DSA verification end to end.

## Alternatives considered

- **Keep three global roles and `admin` self-approval.** Rejected: breaks least
  privilege and separation of duties for privileged endpoint actions.
- **Long-lived shared client token.** Rejected: theft affects the whole client;
  no device proof of possession; no meaningful renewal boundary.
- **PQC-signed bearer tokens (JWT with ML-DSA).** Rejected as the default:
  larger, harder to revoke, and unnecessary when opaque random tokens plus
  device proof-of-possession give shorter exposure. Keep signed tokens only for
  federation/offline verification.
- **Purely classical cryptography now, PQC later.** Rejected: device key and
  policy envelope fields are cheap to make hybrid now, and crypto-agility avoids
  a flag day.

## References

- NIST SP 800-207, Zero Trust Architecture (August 2020)
- NIST SP 800-53 Rev. 5 Release 5.2.0 (August 2025)
- NIST CSF 2.0 (February 2024)
- NIST FIPS 203 (ML-KEM), FIPS 204 (ML-DSA), FIPS 205 (SLH-DSA)
- Canadian Centre for Cyber Security, ITSP.10.033 (31 March 2026)
- `docs/grc/access-governance.md`, ADR 0049 (access governance), ADR 0005
  (security defaults), ADR 0076 (endpoint management agent)

## Implementation notes (31 December 2026)

- Schema: `endpoint_devices`, `endpoint_enrollment_tokens`,
  `endpoint_agent_credentials`, `endpoint_agent_nonces`, plus
  `users.job_functions` and `users.client_scope`.
- Agent routes require device credentials; shared Sanctum agent tokens are
  rejected. Enrollment/renewal/revoke and device listing endpoints implement
  the lifecycle above (24 h access TTL, 15 min single-use enrollment token,
  5 min single-use renewal nonce, atomic rotation and job cancellation).
- Hybrid signatures are Ed25519 + ML-DSA-65. PHP OpenSSL 3.5+ verifies
  natively; the container image builds `agent/cmd/opengrc-pqverify` from Go
  1.27 stdlib for OpenSSL 3.0, and verification fails closed if neither path
  is available.
- Group allowlist, capability bundles, client scope and separation of duties
  live in `config/endpoint_agent.php` and `EndpointAuthorization`.
- OpenGRC group mapping implemented via `job_functions`; fresh-MFA assertion
  implemented via `users.mfa_verified_at` (15-minute window for approvals);
  Authentik allowlisted groups created live.
- Remaining production hardening: hardware-backed device keystores
  (TPM/Secure Enclave) and code-signing certificates are planned in ADR 0079.
  Live ingress (NPM/OpenSSL 3.5.7) was verified negotiating TLS 1.3 with hybrid
  X25519MLKEM768 for `opengrc.swocts.com`.

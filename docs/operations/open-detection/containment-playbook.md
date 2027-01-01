# Open-detection containment playbook (approval candidate)

Status: **Draft - pending four-eyes approval.** Production detection rules
`110420`-`110423` and `110425`-`110429` remain **alert-first** with no active
response until this playbook is approved and a reviewed Wazuh/OPNsense change
is deployed. Only the scoped synthetic validation rule `110424` is wired to
`firewall-drop` (30-second auto-rollback, reserved `192.0.2.123` only).

OpenGRC approval request: **APR-00001** (pending; see section 6).

## 1. Purpose and boundary

This playbook covers containment for ransomware and destructive behaviour
detected by the open detection pilot (ADR 0080, ADR 0081). Wazuh, OPNsense and
other open sensors hold raw telemetry, paths, command lines and response
actions. OpenGRC records the control state, approval record, metadata-only
evidence and post-action validation. No raw logs, command lines, file paths,
credentials or memory are sent to OpenGRC.

Containment is **reversible by default**, scoped to an approved target and time
window, and verified before being recorded as effective. Destructive or
irreversible actions require a separate incident commander plus a second
independent approver (four-eyes) recorded in OpenGRC.

## 2. Roles and separation of duties

| Role | Responsibility | Cannot do |
|---|---|---|
| Requester / incident commander | Opens the OpenGRC approval request, names target, rule/evidence, action, duration and rollback; performs or authorizes action after approval | Approve the same request alone |
| Independent approver | Reviews scope, evidence and rollback; approves or rejects the current OpenGRC approval step | Be the same person as the requester for the destructive step |
| Platform owner | Executes reviewed Wazuh/OPNsense firewall or endpoint change and restores rollback | Self-approve a missing approval |
| Detection/GRC reviewer | Verifies outcome and records metadata-only `behaviour-detection-validation` evidence | Edit the immutable evidence ledger |

The OpenGRC Approval Request chain enforces ordered steps, one approver per step
and a visible admin fallback decision. If no independent second person is
available, the action stays **not approved** and production remains alert-first.

## 3. Action tiers

| Tier | Example | Approval | Maximum duration | Rollback / verification |
|---|---|---|---|---|
| 0: Alert-first | Rules `110420`-`110423`, `110425`-`110429` | Existing monitoring approval | n/a | Triage in Wazuh; no active response |
| 1: Reversible network scoped block | OPNsense temporary block / alias for a specific IP/port; Wazuh `firewall-drop` on a named production rule | OpenGRC ApprovalRequest approved by independent approver before production enablement; per-action approval recorded in incident record | 30 minutes default (hard maximum 4 hours); auto-expiry preferred | Remove rule/alias; confirm firewall state clean; submit timestamped validation evidence |
| 2: Reversible endpoint containment | Isolate/quarantine endpoint via approved network ACL or EDR-free OS policy; revoke a specific session/token | Four-eyes: requester + independent approver; MFA-verified approvals; change window where possible | 4 hours; review every hour | Restore connectivity/token; verify service and user access; record recurrence check |
| 3: Destructive/irreversible | Delete files, disable account permanently, rebuild host, erase credentials | Four-eyes plus documented incident commander decision; separate approval per action | One action per approval | Restore from verified backup; post-incident review; evidence record |

Production automatic containment is **not** enabled by this playbook alone.
Enabling any automatic action requires a reviewed change to Wazuh
`ossec.conf`/OPNsense policy that names the exact rule IDs, timeout, target
scope and rollback, plus a validation run on a reserved/test target before
production use.

## 4. Standard operating procedure

1. **Detect and triage.** Keep the rule alert-first. Capture the alert ID,
   asset, rule ID, timestamp and current evidence record ID in the incident
   channel. Do not paste raw command lines, file paths or personal data into
   OpenGRC; keep raw telemetry in Wazuh/OPNsense.
2. **Decide tier and target.** Write the minimal target, action, duration,
   rollback condition and expected verification result. Confirm it is not a
   false positive and does not block safety/management access.
3. **Open approval request.** Create an OpenGRC ApprovalRequest (or append the
   action to the incident log) with an independent approver. Only the current
   pending step is actionable. The requester must not self-approve a destructive
   action; admin fallback decisions are recorded and reviewed.
4. **Execute only after approval.** Use the reviewed mechanism:
   - OPNsense temporary block/alias or scoped Wazuh `firewall-drop` with a
     timeout and rollback alert.
   - Endpoint isolation via approved network ACL or OS policy; never arbitrary
     remote shell through OpenGRC or the endpoint agent.
   - Credential/session revocation only for the named identity/session.
5. **Verify containment.** Confirm the action is present and effective (for
   example `iptables -S`, OPNsense alias/rule state, blocked probe or endpoint
   isolation check). Record verification time; do not count command execution
   alone as containment.
6. **Rollback.** On expiry or incident closure, remove the block/isolation,
   verify it is gone, and confirm the affected service is healthy.
7. **Record evidence.** Submit metadata-only `behaviour-detection-validation`
   with `response.containmentAttempted`, `containmentResult`,
   `containmentVerified`, detection-to-containment and verification seconds,
   and `recurrenceAfterRemediation`. Run
   `php artisan opengrc:detection:metrics --json` and open
   `/app/detection-efficacy` to verify the scorecard updated.
8. **Review.** For Failed/Partial/Ineffective results, open a remediation action
   and re-test with a new snapshot. Keep history append-only.

## 5. Approved test and production examples (candidate scope)

Initial approved production candidates after approval (exact rule IDs must be
listed in the reviewed Wazuh/OPNsense change; these are not enabled yet):

- `110422` / `110425` / `110426` / `110427` (T1490 recovery inhibition):
  alert-first; if production containment is later approved, scope an automatic
  action only to the host and process rule match with a 30-minute timeout and
  verification/rollback.
- `110423` (T1486 FIM burst): alert-first; containment requires incident
  commander approval because isolating a file server or hypervisor host is
  disruptive.
- `110421` / `110428` / `110429` (T1059.001 encoded PowerShell): alert-first;
  endpoint isolation is Tier 2 and requires four-eyes.
- `110424` remains the scoped synthetic validation rule only; do not expand its
  address scope to production without a new approval record.

## 6. Approval record

| Field | Value |
|---|---|
| Playbook version | 2027-01-01 draft v1 |
| OpenGRC ApprovalRequest | APR-00001 (pending) |
| Requested by | rob@swocts.com (OpenGRC user 2) |
| Requested at | 2027-01-01 |
| Independent approver step | admin@swocts.com (OpenGRC user 1) - pending |
| Approval status | **Pending - not approved; production alert-first** |
| Required before production enablement | Independent approval recorded in OpenGRC, reviewed Wazuh/OPNsense change, scoped synthetic validation, rollback verification |

Do not mark this playbook active or attach production automatic active-response
configuration until the OpenGRC request is approved by a person independent of
the requester and the reviewed change is deployed with rollback evidence.

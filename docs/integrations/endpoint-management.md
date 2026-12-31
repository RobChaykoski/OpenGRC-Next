# Endpoint management: updates, patches, software inventory and compliance

**Scope:** operating-system and application updates, patch policies, endpoint
configuration/software compliance, and software inventory evidence. **Remote
support is out of scope**; screen sharing, remote desktops and remote shells are
a separate tool decision, not part of this model. **ZTNA** is the separate
network-access layer for reaching services; it is not endpoint remote support.

## Tool boundaries

| Need | Tool | How it is used |
|---|---|---|
| Patch and update deployment, patch policies, reboot control, patch audit trail | **PatchMon** | Windows Update + winget patching, Linux/FreeBSD package patching, host policies, dry-run, approval/four-eyes where configured, package inventory and patch reports. Windows patching requires agent **2.1.4+** |
| Software inventory | **PatchMon** package inventory and **Wazuh Syscollector** packages/hotfixes | PatchMon gives a fleet-wide installed package view; Wazuh Syscollector reports installed applications, OS and Windows hotfixes per agent. Neither needs remote support |
| Configuration policy updates and compliance | **Wazuh** SCA + centralized agent configuration | SCA policies (including Windows CIS benchmarks and custom policies) can be delivered per agent group through `agent.conf`; custom checks can require/forbid software or versions. Keep `sca.remote_commands` off unless a reviewed check truly needs command execution |
| Software/update compliance evidence and findings | **OpenGRC** | Wazuh SCA (`sca-compliance`) evidences CM-2/CM-6; PatchMon (`patch-compliance`, `patch-policy`) evidences SI-2; validation rules open findings and keep evidence history |
| DLP policy and endpoint DLP evidence | **OpenDiscoveryEngine + OpenGRC** | ODE handles pre-movement checks; OpenGRC `endpoint-dlp` rule evidences SC-7. ODE remains metadata-only |
| Remote access | **Separate decision** | Do not add remote-support or remote-shell tooling to this scope. Use ZTNA for service access, not for endpoint control |

Fleet was removed on 30 December 2026. The `fleet-posture` evidence type,
deployment command, command-centre entry and `fleet-posture` validation rule are
retired in the repository; the CM-2 baseline rule now uses Wazuh SCA
(`wazuh-sca-baseline`).

## Windows test laptop onboarding (no remote support)

1. **PatchMon agent (2.1.4 or newer):** install the Windows agent from the
   PatchMon server's Add Host/installer flow. Confirm the host reports package
   inventory, pending Windows Updates/winget apps and a successful package
   report. Create a host policy for maintenance window, reboot behaviour and
   approval; do not enable remote access modules for this scope.
2. **Wazuh agent:** install the Windows MSI with the manager and agent group
   from `config/agent_deployment.php`. Enable Syscollector packages/hotfixes
   and the reviewed SCA policy; assign the group so policy updates are delivered
   centrally. Do not enable `sca.remote_commands` unless a reviewed SCA policy
   requires it.
3. **ODE endpoint client:** install the Windows client per the ODE runbook; it
   produces metadata-only endpoint DLP evidence for SC-7.
4. **OpenGRC:** create the asset with owner, hostname and endpoint identifier so
   Wazuh/PatchMon evidence links to it. Keep the software inventory source
   metadata-only; do not store raw file contents or match values.

## Compliance mapping

- **CM-2 Baseline Configuration:** Wazuh `sca-compliance` evidence via the
  `wazuh-sca-baseline` rule (agent active, zero failed/invalid checks, checks
  present, fresh evidence).
- **CM-6 Configuration Settings:** existing Wazuh SCA rule on `sca-compliance`.
- **SI-2 Flaw Remediation:** PatchMon `patch-compliance` (no security updates,
  no reboot pending, reporting fresh) and `patch-policy` (policies exist and
  are assigned).
- **SC-7 Boundary Protection:** ODE `endpoint-dlp` evidence and existing
  network/device controls.
- **Software compliance:** define the approved/required/prohibited software and
  version rules as reviewed Wazuh SCA policies and/or OpenGRC validation rules;
  findings require an owner and remediation. PatchMon package inventory and
  Wazuh Syscollector are the inventory source, not an application allowlisting
  engine by themselves.

## Operational rules

- No remote access features (remote desktop, remote terminal/shell, screen
  sharing) are enabled or exposed as part of this scope.
- Patching uses maintenance windows and approval; no silent reboot. PatchMon
  reports remain the patch audit trail.
- Wazuh SCA policy files delivered through agent groups are reviewed changes;
  keep per-group policies under configuration control and test on the pilot
  host before wider assignment.
- Do not enable Wazuh SCA remote command execution for convenience. If a check
  requires it, document the risk accepted and limit the group.
- Use ZTNA separately for service access; do not treat it as endpoint remote
  support or as a substitute for endpoint policy/update evidence.

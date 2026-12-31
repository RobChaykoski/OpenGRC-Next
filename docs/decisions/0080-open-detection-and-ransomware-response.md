# 0080 - Open detection, ransomware response and internal MDR

Status: proposed; first pilot implemented 31 December 2026 (Wazuh canary FIM,
ransomware-posture evidence contract and SI-4 validation rule)
Date: 2026-12-31

## Context

The estate is an open, self-hosted build. Commercial EDR/XDR/MDR products are
out of scope. The existing OpenGRC endpoint agent is deliberately a narrow,
stdlib-only Go management client for inventory, compliance and approved updates
(ADR 0076). It must not become a kernel-level EDR or telemetry sensor.

Ransomware needs prevention, behaviour detection, containment and recovery.
Existing assets include Wazuh (SCA/FIM/Syscollector), Suricata/Zeek on the
network, OPNsense as the perimeter firewall and telemetry source, OpenGRC for
governance/evidence, OpenDetectionEngine for detection content, OpenCyberRange
for adversary emulation, and Reporting/OTel for metrics. ZTNA (Octelium) is a
separate access plane.

## Decision

1. **No commercial EDR/XDR/MDR.** The open stack is Wazuh + Falco/Tetragon
   (Linux eBPF) + osquery/Velociraptor (hunting/response) + OPNsense/Suricata/
   Zeek (network) + OpenDetectionEngine (Sigma/YARA lifecycle) +
   OpenCyberRange (validation) + OpenGRC (control and evidence authority).
   Sysmon is optional only (free but proprietary); fully open defaults use
   native Windows Event Forwarding/4688 + Wazuh.
2. **Keep the OpenGRC endpoint agent minimal.** No kernel driver, eBPF, ETW
   consumer, behaviour analytics, scan engine, remote shell or plugin loader in
   the agent. Ransomware telemetry lives in the separate open sensor layer.
   Canary/honeytoken files are watched by Wazuh FIM/auditd/Falco, not the agent.
3. **OPNsense is the network telemetry and enforcement point where it fits:**
   zone segmentation, default-deny egress, DNS sinkhole/blocklists, Suricata
   alerts, firewall/syslog telemetry into Wazuh, and scoped, expiring quarantine
   or block rules for containment. It is not an endpoint EDR. Response starts
   alert-first; automatic containment requires an approved playbook and
   four-eyes where the action is destructive. Management WebGUI/API/SSH stay off
   ZTNA/WAF.
4. **Behaviour analytics is deterministic first.** High-signal Sigma/YARA and
   Wazuh/Falco rules (shadow-copy/backup tampering, log clearing, LOLBin process
   lineage, credential access, mass file rename/write bursts, anomalous egress)
   plus canary files and per-host rate/volume baselines in
   OpenDetectionEngine/Reporting. No black-box ML in the first phase.
5. **Response is structured and reversible.** Kill/quarantine/collect actions
   use Wazuh active-response, Falco/Tetragon, Velociraptor or OPNsense API with
   scoped least-privilege credentials, expiry and rollback; approval is recorded
   in OpenGRC. No arbitrary shell via OpenGRC or the endpoint agent.
6. **OpenGRC stores metadata only.** Add hash-verified evidence contracts for
   `ransomware-posture` / `endpoint-detection-posture` (canary health/last
   trigger, sensor coverage/freshness, backup tamper protection, egress policy,
   last detection/containment exercise) and reuse `detection-coverage`. Raw
   telemetry, command lines, file paths, match values and memory stay in the
   detection tools; no raw data in OpenGRC or AI prompts.
7. **Internal OpenMDR replaces a commercial managed service.** Runbooks,
   severity/triage matrix, on-call/escalation, containment authorization,
   OpenCyberRange exercises and MTTD/MTTR metrics are operated internally on
   Wazuh/Alertmanager/Reporting/OpenGRC. Any future external service would need
   a new ADR and vendor/privacy review.
8. **Backups remain part of the control.** Offline/immutable restic/Proxmox
   backups, verified restores and separated credentials are mandatory against
   ransomware, not optional.

## Consequences

- Detection/response capability is open and inspectable, but does not claim
  kernel-level prevention or vendor-certified EDR rollback; GRC reporting must
  state that boundary.
- Additional self-hosted services (Falco/Tetragon, Velociraptor if adopted)
  need their own SSO, retention, backups and licence checks against
  `docs/OSS-POLICY.md`; they run separately, not linked into OpenGRC.
- Canary files and OPNsense egress controls give high-value, low-cost early
  detection/containment but require tuning and OpenCyberRange validation.
- Commercial EDR/MDR procurement is explicitly rejected for this build; revisit
  only with a new accepted ADR.

## References

- ADR 0076 endpoint management agent, ADR 0021 detection rules as evidence,
  ADR 0064 network posture evidence, ADR 0071 OPNsense reporting boundary,
  `docs/integrations/detection-coverage.md`,
  `docs/integrations/wazuh-evidence.md`,
  `docs/operations/octelium-ztna.md`.

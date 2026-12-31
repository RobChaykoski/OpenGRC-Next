# Behavioural validation plan — open detection pilot

Status: first two controlled tests recorded on 31 December 2026 (ADR 0081).
This is the working test plan for the open detection / ransomware response
pilot (ADR 0080). It is deliberately separate from tool-activity reporting:
each record says whether a tested behaviour was observed, whether the resulting
alert was investigated correctly with usable context, and whether an approved
response demonstrably stopped the behaviour.

## What has been tested so far

Five controlled tests have been submitted as `behaviour-detection-validation`
snapshots through `submit_behaviour_validation.py`. The raw Wazuh alerts remain
in Wazuh; the run JSON files contain metadata only:

| External id | Evidence id | ATT&CK | Detection | Latency | Context | Response |
|---|---|---|---|---|---|---|
| `manual:wazuh-canary-fim-manager-20261231` | 2757 | T1565.001 | rule 550 | 0.5s upper bound | asset only | not attempted |
| `manual:wazuh-canary-fim-endpoint-rtx-20261231` | 2759 | T1565.001 | rule 550 | 1.7s upper bound | asset only | not attempted |
| `manual:wazuh-powershell-encoded-20261231` | 2774 | T1059.001 | rule 110421 | 1.7s | asset + process | not attempted |
| `manual:wazuh-recovery-inhibition-attempt-20261231` | 2775 | T1490 | rule 110422 | 1.8s | asset + process | not attempted |
| `manual:wazuh-canary-fim-mass-encryption-sim-20261231` | 2776 | T1486 | rule 110423 (+553/554) | 1.8s | asset only | not attempted |

Test caveats:

- **T1565.001 (canary FIM)**: controlled file modification of canary files on
  the manager host and RTX; latency is an upper bound from syscheck
  `mtime_after` (1-second resolution) to the archive alert timestamp.
- **T1059.001 (encoded PowerShell)**: a benign encoded PowerShell command was
  executed on RTX; the Windows PowerShell classic channel event 400 carries the
  `HostApplication` command line and Wazuh rule 110421 detected it. Context has
  asset and process/command line (process `true`), but no actor identity or
  network context.
- **T1490 (recovery inhibition)**: a non-elevated attempt to run the shadow-copy
  deletion command on RTX was denied by Windows permissions (nothing was
  deleted); rule 110422 detected the attempt from the PowerShell command line.
  This validates attempt detection, not a successful destructive deletion;
  successful-path testing needs an isolated lab VM.
- **T1486 (mass encryption/rename simulation)**: eight disposable lab files
  under `C:\Users\rob\OpenGRC-Canary\ransomware-sim-20261231` were XOR-encrypted
  and renamed to `.locked`; 16 FIM events (553/554) fired within ~1.5s and
  composite rule 110423 alerted twice on the burst. This is a synthetic
  encryption/rename simulation on disposable files, not real ransomware; context
  is asset-only because FIM does not link the actor process.
- Identity, process (FIM only), and network context are still missing on most
  tests. Response was not attempted on any test because active response is
  disabled (alert-first).

Scorecard at `2026-12-31T21:32:00Z` (`php artisan opengrc:detection:metrics --json`):

- Tested behaviours: **5**; detected 5, partial 0, missed 0, unknown 0.
- Validated behavioural detection coverage: **100% of tested behaviours**
  (5 tests) — not a claim of overall threat coverage.
- Observability (expected Wazuh telemetry present): **100%** (5/5).
- Investigation decision accuracy: **100%** (5/5); evidence preservation
  **100%** (5/5); reopen rate **0%** (0/5).
- Detection context completeness: **0%** (0/5) — identity 0/5, asset 5/5,
  process 2/5, network 0/5. Process context now exists for PowerShell-derived
  detections; identity and network correlation remain gaps.
- Response effectiveness, detection-to-containment time and recurrence:
  **Unknown** (0 containment attempts).
- BDI: observability 100%, recognition 100%, investigation 100%, response
  unknown; composite **Unknown/null** because the response component has no
  population.

## Planned controlled behaviours

All tests are authorised synthetic tests in OpenCyberRange labs or the isolated
canary pilot scope. Do not run attack simulations on production endpoints
outside an approved test window. Raw telemetry stays in Wazuh / OPNsense /
lab tools; only metadata is submitted to OpenGRC.

| Priority | ATT&CK behaviour | Test method | Expected telemetry | Expected detection / gap | Status |
|---|---|---|---|---|---|
| 1 | T1486 Data Encrypted for Impact | Synthetic encryption/rename burst on disposable canary-watch files | Wazuh FIM + mass-change rule 110423 | Detected on RTX (evidence 2776); successful real-crypto/ransomware lab run and response still open | **validated (simulation)** |
| 2 | T1490 Inhibit System Recovery | Non-elevated attempt on RTX (denied by permissions); later isolated lab VM for successful deletion | Windows PowerShell event 400 command line, Wazuh rule 110422 | Detected attempt (evidence 2775); successful deletion path not run on production workstation | **validated (attempt)** |
| 3 | T1059.001 PowerShell | Benign encoded PowerShell command on RTX | Windows PowerShell classic event 400 HostApplication, Wazuh rule 110421 | Detected (evidence 2774); process context present, identity/network missing | **validated** |
| 4 | T1070.001 Clear Windows Event Logs | Lab Windows VM: controlled event log clear | Windows Security 1102 / Wazuh | Detection rule not yet validated; lab VM needed | planned |
| 5 | T1562.001 Impair Defenses | Lab: disable/stop a monitored service | Wazuh FIM/SCA/service state | No validated detection yet | planned |
| 6 | T1041 Exfiltration Over C2 Channel | OpenCyberRange network lab with synthetic C2 DNS/HTTP egress | OPNsense filterlog/syslog, Suricata/Zeek, Wazuh | OPNsense telemetry is arriving but rule 110420/egress policy not yet exercised by an attack simulation | planned |
| 7 | T1021.002 SMB/Admin Shares | Lab lateral movement exercise | Windows logon events + network telemetry | Cross-platform correlation not yet built | planned |
| 8 | T1059.001 / T1490 via 4688 process creation | Enable Windows process creation auditing or Sysmon in the lab | Security 4688/WEF or Sysmon + Wazuh | RTX is non-elevated; 4688/script-block auditing and Sysmon are not enabled | planned |

The priority is now a **containment-verified** exercise (only after an approved
response playbook with rollback exists) and a **successful-destruction lab**
test for T1490/T1070.001, so the scorecard stops being dominated by
canary/FIM-observable behaviours and the response component gets a population.

Local Wazuh detection rules installed at
`/var/ossec/etc/rules/swocts_open_detection_rules.xml` (repo copy
[`swocts_open_detection_rules.xml`](swocts_open_detection_rules.xml)):

- **110421** (level 10, T1059.001): Windows PowerShell classic event 400 with
  `HostApplication` containing a PowerShell/pwsh encoded-command switch.
- **110422** (level 12, T1490): Windows PowerShell event 400 with
  `HostApplication` matching shadow-copy/backup/recovery inhibition commands.
- **110423** (level 12, T1486): composite rule — 6 or more `syscheck` events in
  60 seconds (currently not agent-scoped; note for tuning if other agents
  produce FIM bursts).

The `canary-pilot` agent group config now also collects the Windows PowerShell
classic and PowerShell Operational event channels (raw command lines stay in
Wazuh only; OpenGRC receives metadata). The classic channel captures all
PowerShell command lines on RTX, so treat Wazuh archive retention/access as
sensitive.

## Recording a validation run

1. Prepare a metadata-only run JSON in the `opengrc.behaviour-detection-validation/v1`
   shape (see `docs/integrations/behaviour-detection-validation.md`).
2. Validate locally with the submitter:

   ```bash
   python3 /opt/opengrc-open-detection/submit_behaviour_validation.py \
     /opt/opengrc-open-detection/validation-runs/<run>.json --dry-run
   ```

   The submitter rejects unknown fields, raw logs, paths, command lines or
   other disallowed content, computes canonical-JSON SHA-256 and never prints
   the token.
3. Submit with a client-bound `evidence.write` token (for the Wazuh-host pilot,
   the root-only producer config supplies `opengrc_url`/`opengrc_token`):

   ```bash
   sudo /usr/bin/python3 /opt/opengrc-open-detection/submit_behaviour_validation.py \
     /opt/opengrc-open-detection/validation-runs/<run>.json \
     --config /etc/swocts/ransomware-posture.json
   ```

4. Recompute the separate detection, investigation and response outcomes:

   ```bash
   php artisan opengrc:detection:metrics --json
   ```

5. Open remediation actions for every missed detection, context gap, wrong
   investigation decision or ineffective/unverified containment. Re-run a
   record with the same external id and a later `capturedAt` once the fix is
   validated; history remains append-only in the evidence ledger.

## Open engineering gaps surfaced by the first records

1. **Detection context completeness (0/4 full)**: FIM rule 550 has asset and
   file-owner data but no actor identity, process lineage or network context.
   Next: enable and validate Windows 4688/Event Forwarding or optional Sysmon
   in the lab, add process-correlation rules, and correlate identity/network
   events for the same host/time window.
2. **Response efficacy unmeasured**: no active response/containment is enabled.
   Next: approve an alert-first playbook with reversible scoped actions
   (OPNsense temporary block/quarantine, Wazuh active-response with rollback,
   credential revocation) and record attempt, verification and
   detection-to-containment time.
3. **Detection breadth**: only canary FIM file modification has been validated.
   Next: execute the priority lab behaviours above and submit one record per
   behaviour/test run; keep missed/partial results visible.
4. **Telemetry depth**: Falco/Tetragon/osquery/Velociraptor sensors are not yet
   deployed; OPNsense attack-path validation and Sysmon/WEF process telemetry
   are outstanding.

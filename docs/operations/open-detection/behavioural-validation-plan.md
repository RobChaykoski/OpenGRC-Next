# Behavioural validation plan — open detection pilot

Status: first two controlled tests recorded on 31 December 2026 (ADR 0081).
This is the working test plan for the open detection / ransomware response
pilot (ADR 0080). It is deliberately separate from tool-activity reporting:
each record says whether a tested behaviour was observed, whether the resulting
alert was investigated correctly with usable context, and whether an approved
response demonstrably stopped the behaviour.

## What has been tested so far

Two controlled Wazuh FIM canary tests (file modification) have been submitted as
`behaviour-detection-validation` snapshots through `submit_behaviour_validation.py`.
The raw Wazuh alerts remain in Wazuh; the run JSON files contain metadata only:

| External id | Evidence id | ATT&CK | Detection | Latency (upper bound) | Context | Response |
|---|---|---|---|---|---|---|
| `manual:wazuh-canary-fim-manager-20261231` | 2757 | T1565.001 | detected, rule 550 | 0.5s | asset only | not attempted |
| `manual:wazuh-canary-fim-endpoint-rtx-20261231` | 2759 | T1565.001 | detected, rule 550 | 1.7s | asset only | not attempted |

- The latency is a conservative upper-bound estimate from the syscheck
  `mtime_after` (1-second resolution) to the Wazuh archive alert timestamp.
- The tests were **file modification** of canary files, mapped to T1565.001
  (Stored Data Manipulation). They are not an encryption simulation (T1486) and
  not a test of the full threat landscape.
- Identity, process and network context were marked `false`: the FIM event has
  the file owner and agent identity, not the actor's logon/process lineage or
  network connection. Response was not attempted because active response is
  disabled (alert-first).

Scorecard at `2026-12-31T21:15:40Z` (`php artisan opengrc:detection:metrics --json`):

- Tested behaviours: **2**; detected 2, partial 0, missed 0, unknown 0.
- Validated behavioural detection coverage: **100% of tested behaviours**
  (2 tests) — not a claim of overall threat coverage.
- Observability (expected Wazuh FIM telemetry present): **100%** (2/2).
- Investigation decision accuracy: **100%** (2/2); evidence preservation
  **100%** (2/2); reopen rate **0%** (0/2).
- Detection context completeness: **0%** (0/2) — identity 0/2, asset 2/2,
  process 0/2, network 0/2. Process and network context are the clear gaps.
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
| 1 | T1486 Data Encrypted for Impact | OpenCyberRange ransomware lab or isolated disposable test share; encrypt decoy files | Wazuh FIM/canary + mass-write/rename rules; endpoint process telemetry | Canary file 550 exists; mass rename/encrypt burst rule not yet validated; process lineage missing | planned |
| 2 | T1490 Inhibit System Recovery | Lab Windows VM: controlled shadow-copy deletion attempt | Windows 4688/Event Forwarding, Wazuh rules | Detection rule and process telemetry not yet validated | planned |
| 3 | T1070.001 Clear Windows Event Logs | Lab Windows VM: controlled event log clear | Windows Security 1102 / Wazuh | Detection rule not yet validated | planned |
| 4 | T1059.001 PowerShell | Atomic Red Team in lab: benign encoded/LOLBin command | Windows 4688/WEF + Wazuh, optional Sysmon | Process context gap; rule validation needed | planned |
| 5 | T1562.001 Impair Defenses | Lab: disable/stop a monitored service | Wazuh FIM/SCA/service state | No validated detection yet | planned |
| 6 | T1041 Exfiltration Over C2 Channel | OpenCyberRange network lab with synthetic C2 DNS/HTTP egress | OPNsense filterlog/syslog, Suricata/Zeek, Wazuh | OPNsense telemetry is arriving but rule 110420/egress policy not yet exercised by an attack simulation | planned |
| 7 | T1021.002 SMB/Admin Shares | Lab lateral movement exercise | Windows logon events + network telemetry | Cross-platform correlation not yet built | planned |

The priority is to add at least one **non-FIM** behaviour (T1490 or T1059.001)
and one **containment-verified** exercise (only after an approved response
playbook with rollback exists), so the scorecard stops being dominated by
canary file modification.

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

# Behavioural detection validation evidence

Status: **contract implemented 31 December 2026** (ADR 0081). OpenGRC accepts
`behaviour-detection-validation` snapshots on the hash-verified external
evidence API. This records controlled tests of whether detection,
investigation and response actually work — not tool activity counts.

## Payload (`opengrc.behaviour-detection-validation/v1`)

One record per tested behaviour/test run; the external id identifies the stable
unit (for example `atomic:T1059.001-1`). New snapshots with a later `capturedAt`
supersede earlier ones. Only metadata crosses the boundary; no commands,
payloads, raw logs, file paths, prompts, credentials or learner rows.

```json
{
  "schema": "opengrc.behaviour-detection-validation/v1",
  "test": {
    "id": "atomic:T1059.001-1",
    "source": "atomic-red-team",
    "behaviourId": "T1059.001",
    "framework": "MITRE ATT&CK",
    "d3fend": ["D3-PSA"],
    "nist80061Phase": "Detection",
    "labRef": "CH_LIN05_Detection",
    "controlled": true,
    "synthetic": true,
    "executedAt": "2026-12-31T20:00:00Z"
  },
  "telemetry": {
    "expectedSources": ["wazuh", "sysmon", "opnsense"],
    "observedSources": ["wazuh", "sysmon"],
    "context": {
      "identity": true,
      "asset": true,
      "process": true,
      "network": false
    }
  },
  "detection": {
    "result": "detected",
    "latencySeconds": 14,
    "ruleIds": ["rule:100200"]
  },
  "investigation": {
    "decision": "true_positive",
    "decisionCorrect": true,
    "contextComplete": false,
    "reopened": false
  },
  "response": {
    "containmentAttempted": true,
    "containmentResult": "effective",
    "containmentVerified": true,
    "detectionToContainmentSeconds": 48,
    "verificationSeconds": 12,
    "recurrenceAfterRemediation": false
  },
  "evidence": {
    "preserved": true,
    "artifactHashes": ["sha256:..."]
  }
}
```

Field rules:

- `test.source` is one of `atomic-red-team`, `caldera`, `opencyberrange`,
  `manual`, or another short producer label; `test.behaviourId` is an ATT&CK
  technique/behaviour id. `d3fend` and `nist80061Phase` are optional metadata.
- `detection.result` is `detected`, `partial`, `missed` or `unknown`.
- `investigation.decisionCorrect` is a boolean only when the expected outcome
  was known (controlled test) or a reviewer recorded an accuracy judgement;
  otherwise omit or null and it is excluded from accuracy denominator.
- `telemetry.context` has four booleans: identity, asset, process, network.
  Detection Context Completeness requires all four true and is assessed only
  where at least one record carried the block.
- `response.containmentResult` is `effective`, `partial`, `ineffective`,
  `not_attempted` or `unknown`; Response Effectiveness Rate counts verified
  effective containment over attempts.
- No raw values. Rule ids/artifact hashes are identifiers only.

## Submit

```bash
POST /api/v1/evidence
Authorization: Bearer <client-bound token with evidence.write>
Content-Type: application/json

{
  "id": "atomic:T1059.001-1",
  "sha256": "<sha256 of canonical JSON of evidence>",
  "evidenceType": "behaviour-detection-validation",
  "capturedAt": "2026-12-31T20:00:00Z",
  "evidence": { "...": "opengrc.behaviour-detection-validation/v1 payload" }
}
```

Source names are `Behaviour detection validation: <client>`. As with all
external evidence types, OpenGRC stores the record as `Unknown`; validation
rules or the metrics command decide any control or measurement reading.

## Compute metrics

```bash
php artisan opengrc:detection:metrics
php artisan opengrc:detection:metrics --json
```

The command evaluates the latest snapshot per external id and outputs the
separate detection, investigation and response measures plus the BDI component
scores. The same live calculation is rendered in the OpenGRC UI at
`/app/detection-efficacy` (Assurance navigation, dashboard section and
executive report), alongside the latest validation snapshots and the latest
`ransomware-posture` snapshot with its SI-4 validation result. See
[`docs/operations/open-detection/behavioural-detection-metrics.md`](../operations/open-detection/behavioural-detection-metrics.md)
for definitions, denominators, BDI rules and reporting caveats.

## Submitting a run

`docs/operations/open-detection/submit_behaviour_validation.py` (installed on
the Wazuh manager as `/opt/opengrc-open-detection/submit_behaviour_validation.py`)
reads one run JSON in this shape, rejects unknown fields so raw logs, paths,
commands or learner data cannot be added accidentally, computes the
canonical-JSON SHA-256 and posts it. Use `--dry-run` to validate locally; pass
`--config` pointing at a root-only JSON file with `opengrc_url` and
`opengrc_token` (an `evidence.write` token bound to the client, e.g. `wazuh`).
For the current pilot the existing `/etc/swocts/ransomware-posture.json` config
is reused.

Eleven records are stored in `docs/operations/open-detection/validation-runs/`:
two controlled Wazuh canary FIM tests (evidence **2757** manager and **2759**
RTX, T1565.001), an encoded PowerShell test (evidence **2774**, T1059.001), a
non-elevated recovery-inhibition attempt (evidence **2775**, T1490), a
synthetic encryption/rename burst (evidence **2776**, T1486), a scoped
active-response containment validation (evidence **2929**, T1110.001:
synthetic invalid-user SSH event from reserved `192.0.2.123`, rule 110424,
`firewall-drop` verified and auto-rolled back at 30 seconds), three
Sysmon-backed records (**3327**, **3328**, **3365** for T1490/T1059.001,
including the first full four-dimension context), and two 4104/4688 records on
RTX (**3636** T1490 rules 110422/110425/110426; **3637** T1059.001 rules
110421/110428/110429). The scorecard at `2027-01-02T03:03:53Z` shows 11
tested/detected, 100% coverage of the tested set, 100%
observability/decision accuracy/evidence preservation, **full detection
context completeness 9.1% (1/11)** (identity 5/11, asset 11/11, process 7/11,
network 2/11), response effectiveness 100% (1/1 verified containment),
detection-to-containment 0.1s (sample 1), recurrence 0% (0/1) and BDI
composite 100.0% (proposed internal indicator with a tiny sample; read
components and denominators). Production detection rules remain alert-first;
the containment configuration is scoped to validation rule 110424 only.
Local 4688 auditing is enabled on RTX with built-in 67027 tuned to level 0.
See
[`docs/operations/open-detection/behavioural-validation-plan.md`](../operations/open-detection/behavioural-validation-plan.md)
for the working test plan, caveats and gaps.

# Behavioural detection measurement programme

Status: **contract + calculation implemented 31 December 2026** (ADR 0081).
This is the measurement design for the open detection/internal MDR build
(ADR 0080), informed by the operator's security-operations metrics review.

## Why this exists

Alert counts, incidents closed, MTTD/MTTR and deployed agents measure what
tools and queues did. They can improve while real defensive capability gets
worse. This programme instead asks: **of the malicious behaviours exercised in
our environment, how many did we recognise, investigate correctly and
demonstrably stop?**

It reports three outcomes separately:

| Outcome | Question | Primary measures |
|---|---|---|
| Detection efficacy | Can we recognise malicious behaviour? | Validated Behavioural Detection Coverage, Missed Detection Rate, partial detections, telemetry observability |
| Investigation efficacy | Can we correctly understand what happened? | Analyst decision accuracy, Detection Context Completeness, reopen rate, evidence preservation |
| Response efficacy | Can we demonstrably stop the activity? | Response Effectiveness Rate, Detection-to-Containment Time median/p90, containment verification, recurrence after remediation |

## Definitions and denominators

Metrics are computed from the latest `behaviour-detection-validation` snapshot
per external id (ADR 0081 contract). All rates are percentages rounded to one
decimal; `null` means there is no assessed population, never zero.

| Metric | Numerator | Denominator | Notes |
|---|---|---|---|
| Validated Behavioural Detection Coverage | `detected` | `detected + partial + missed` | partial and missed reported separately; `unknown` excluded and reported as unvalidated |
| Missed Detection Rate | `missed` | `detected + partial + missed` | same finalised test denominator as coverage |
| Detection Validation Rate | `detected + partial + missed` | all latest records | share of records with a finalised result |
| Observability (BDI component) | tests with all expected telemetry sources observed | tests with non-empty expected sources | expected/observed sources are metadata; raw telemetry stays in tools |
| Recognition (BDI component) | `detected` | finalised tests | partial detections are not treated as full detection |
| Detection Context Completeness | tests with identity + asset + process + network all true | tests with a `telemetry.context` block | report per-dimension counts too |
| Investigation Decision Accuracy (BDI Investigation component) | `decisionCorrect = true` | tests with non-null `decisionCorrect` | unjudged tests excluded and counted |
| Investigation Reopen Rate | `reopened = true` | tests with boolean `reopened` | history remains append-only in evidence |
| Response Effectiveness Rate (BDI Response component) | `containmentResult = effective` AND `containmentVerified = true` | tests with `containmentAttempted = true` | command execution alone is not containment |
| Detection-to-Containment Time | values of `detectionToContainmentSeconds` | sample count | median and nearest-rank p90; report sample count |
| Containment Verification Rate | `containmentVerified = true` | containment attempts | separate from effectiveness |
| Recurrence After Remediation Rate | `recurrenceAfterRemediation = true` | tests where boolean was recorded | report scope and period |
| Evidence Preservation Rate | `evidence.preserved = true` | tests where boolean was recorded | artifact hashes/refs never raw content |

Illustrative calculation (not a benchmark): 60 finalised behaviours tested;
42 `detected`, 6 `partial`, 12 `missed` → coverage 70.0%, missed rate 20.0%,
partial 10.0%. If only 45 of 50 containment attempts are verified effective,
Response Effectiveness Rate is 90.0%.

## Behavioural Detection Integrity (BDI)

BDI is a proposed internal composite with four components, always reported
alongside the composite and denominators:

| Dimension | Score |
|---|---|
| Observability | expected telemetry availability |
| Recognition | finalised detection coverage |
| Investigation | decision accuracy |
| Response | verified response effectiveness |

The composite is the unweighted average **only when all four components have a
population**; otherwise it is `null` with the missing components named. It is
not an industry standard, must not be used as a management target until
weighting is validated, and can conceal a serious weakness if shown without its
components. OpenGRC shows the components and sample sizes next to any composite.

## What not to report alone

Number of alerts, incidents closed, MTTD, MTTR, correlation rule count, agent
deployment percentage, false-positive rate and blocked-attack count are not
efficacy evidence on their own. They say nothing definitive about missed
behaviour, accuracy of investigation, or whether containment actually worked.
Keep them as operational workload context, not the scorecard.

## Scope honesty

Coverage is coverage of **tested behaviours**, not the entire threat landscape.
Always report test count, period, behaviour catalogue source (ATT&CK behaviour
ids / D3FEND capability ids / NIST SP 800-61 phase) and known misses in the
tested set. A high rate over a narrow or stale test set is a coverage gap.
Unvalidated or `unknown` tests stay visible as data gaps.

## Providers and workflow

1. **Design the test:** choose an ATT&CK behaviour, expected telemetry sources,
   expected detection/response, D3FEND mapping, NIST SP 800-61 phase, and an
   OpenCyberRange/lab scenario ref.
2. **Run controlled validation:** OpenCyberRange, Atomic Red Team or Caldera
   executes the behaviour in an authorised synthetic/lab scope.
3. **Record facts:** Wazuh/Falco/Tetragon/OPNsense/Suricata/Zeek/osquery/
   Velociraptor own raw telemetry; the analyst records detection result,
   context completeness, decision correctness, containment result and
   verification.
4. **Push metadata:** submit `behaviour-detection-validation` evidence via
   `POST /api/v1/evidence` with a client-bound `evidence.write` token.
5. **Review:** run `php artisan opengrc:detection:metrics --json`; compare
   detection, investigation and response outcomes; open remediation actions in
   OpenGRC for blind spots, context gaps, missed detections, ineffective
   containment or stale tests. A future UI scorecard is optional; this command
   and the evidence contract are the source of truth.

## First operational scorecard (31 December 2026)

Five controlled tests were recorded: two canary FIM modifications (evidence
**2757** manager, **2759** RTX; T1565.001, rule 550), an encoded PowerShell
command on RTX (**2774**; T1059.001, rule 110421), a non-elevated shadow-copy
deletion attempt on RTX (**2775**; T1490, rule 110422, denied by permissions),
and a synthetic XOR-encryption/rename burst on disposable canary-watch files
(**2776**; T1486, composite rule 110423). The command reports:

| Measure | Value | Reading |
|---|---|---|
| Tested behaviours | 5 | 3 canary/FIM tests + encoded PowerShell + recovery-inhibition attempt; not the whole threat landscape |
| Validated behavioural detection coverage | 100.0% | 5 detected / 5 finalised; partial 0, missed 0, unknown 0 |
| Missed detection rate | 0.0% | same small test set |
| Observability | 100.0% (5/5) | expected Wazuh telemetry present |
| Decision accuracy | 100.0% (5/5) | controlled tests, expected true-positive decision |
| Detection context completeness | 0.0% (0/5) | asset 5/5; identity 0/5, process 2/5, network 0/5 |
| Reopen rate | 0.0% (0/5) | no reopen history yet |
| Evidence preservation | 100.0% (5/5) | raw alerts remain in Wazuh |
| Response effectiveness | Unknown | 0 containment attempts (active response disabled) |
| Detection-to-containment time | Unknown | sample 0 |
| Recurrence after remediation | Unknown | not assessed |
| BDI components | O 100%, R 100%, I 100%, Response Unknown | composite `null`; missing component `response` |

The same numbers are rendered live in the OpenGRC web UI at
`/app/detection-efficacy` (Assurance group), in a dashboard section, and as a
summary in the executive assurance report/PDF. The page reads the ledger and
validation tables on every render: it has no stored copy to go stale, shows
Unknown for an empty population, and lists the latest validation snapshots and
latest ransomware posture/SI-4 result with links to the evidence records.

The scorecard is intentionally small and exposes the real gaps: detection works
on the five tested behaviours, investigation decisions were correct, process
context improved to 2/5 via PowerShell command-line telemetry, but identity and
network context are still absent (0/5 complete) and response efficacy cannot be
claimed without containment attempts and verification. The working test plan,
including the caveats about the non-elevated T1490 attempt and synthetic T1486
simulation, is [`behavioural-validation-plan.md`](behavioural-validation-plan.md).

## Using OpenCyberRange / Atomic / Caldera

- Store the raw test run and telemetry in the range/detection tools; OpenGRC
  receives only the allowlisted validation summary and optional artifact
  hashes/reference ids.
- Do not send learner identities, raw command lines, payloads, flag values,
  log lines, prompts or file paths.
- Test one behaviour per record so misses are visible; do not average away
  missed techniques in a tool-level aggregate.

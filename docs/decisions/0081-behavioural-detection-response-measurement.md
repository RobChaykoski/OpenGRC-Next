# 0081 - Measure behavioural detection, investigation and response efficacy, not tool activity

Status: accepted
Date: 2026-12-31

## Context

Security operations reporting commonly measures what tools did: alerts
generated, incidents closed, rules deployed, mean time to respond and agents
deployed. Those numbers can improve while real detection capability
deteriorates: noisy tools generate more alerts, tuning hides malicious
behaviour, closed incidents were investigated superficially, and containment
commands ran without stopping the activity.

The estate is being built as an open detection and internal MDR programme
(ADR 0080). It needs a measurement model that answers a harder question: of the
malicious behaviours exercised in our environment, how many did we recognise,
investigate correctly, and demonstrably stop? The measurement must be
defensible, bounded to tested behaviours, and separate the three outcomes so a
strong average cannot conceal a weak dimension.

## Decision

1. **Three separate outcomes.** OpenGRC reports **detection efficacy**,
   **investigation efficacy** and **response efficacy** separately. A single
   blended score is allowed only as a clearly labelled, unvalidated composite
   with all component scores and denominators beside it.
2. **Controlled behavioural validation records.** Each controlled test is
   submitted as a metadata-only `behaviour-detection-validation` evidence
   snapshot (`opengrc.behaviour-detection-validation/v1`). One record describes
   one tested behaviour or test run, not one tool summary. It records:
   - the ATT&CK behaviour, optional D3FEND countermeasure, NIST SP 800-61 phase,
     test source (`atomic-red-team`, `caldera`, `opencyberrange`, etc.), lab
     reference and whether the test was synthetic/controlled;
   - expected and observed telemetry sources (no raw logs);
   - detection result (`detected`, `partial`, `missed`, `unknown`), optional
     detection latency and rule identifiers (no rule bodies);
   - investigation decision, whether the decision was correct, whether identity,
     asset, process and network context were complete, and whether the case was
     reopened;
   - containment attempt/result/verification, optional detection-to-containment
     and containment-verification seconds, and recurrence after remediation;
   - evidence reference hashes/counts and whether evidence was preserved.
3. **Boundary.** OpenCyberRange, Caldera or Atomic Red Team executes the test;
   Wazuh, Falco/Tetragon, OPNsense, Suricata, Zeek, osquery or Velociraptor own
   raw telemetry; analysts record decisions. OpenGRC receives only the aggregate
   metadata above. No raw commands, payloads, log lines, prompts, file paths,
   credentials or learner records are stored in this evidence type.
4. **Priority metrics.** OpenGRC computes and reports:
   - **Validated Behavioural Detection Coverage** = detected / finalised tested
     behaviours (partial and missed reported separately; unknown/unvalidated
     excluded from the denominator and shown as data gaps);
   - **Missed Detection Rate** = missed / finalised tested behaviours;
   - **Detection-to-Containment Time** = median and p90 seconds from actionable
     detection to verified containment, with the sample count;
   - **Detection Context Completeness** = tests with all four context dimensions
     complete / tests with context assessed;
   - **Response Effectiveness Rate** = verified effective containment /
     containment attempts;
   - **Behavioural Detection Integrity (BDI)** components: Observability
     (expected telemetry available), Recognition (detection coverage),
     Investigation (correct decision rate) and Response (response
     effectiveness). The composite is the unweighted average only when all four
     components have a population; otherwise it is `null`. BDI is a proposed
     internal indicator, not an industry standard or a management target until
     weights and validation are agreed.
5. **Additional supporting measures.** Report detection validation rate,
   observability gaps, investigation reopen rate, context completeness split by
   dimension, evidence preservation rate, containment verification sample and
   recurrence-after-remediation rate when present. Do not present
   tool-activity counts (alerts, incidents closed, rules, agent deployment,
   MTTD/MTTR) as evidence of efficacy on their own.
6. **Scope honesty.** Coverage is always reported as coverage of tested
   behaviours, with test count and period. A 70% success rate across 60 tests
   does not claim 70% coverage of the threat landscape. Absent or unvalidated
   tests remain Unknown, never Effective.
7. **Method alignment.** Tests map to MITRE ATT&CK behaviours, optional MITRE
   D3FEND defensive capabilities and NIST SP 800-61 detection/response/recovery
   phases. OpenCyberRange labs (and Atomic Red Team/Caldera where run in a lab)
   supply controlled validation; OpenGRC owns the evidence ledger, metric
   computation and review trail.

## Consequences

- OpenGRC can report whether detection, investigation and response actually
  worked on tested behaviours instead of reporting tool output volume.
- The measurement program is only as good as test coverage and reviewer honesty;
  missing telemetry, incomplete context or `unknown` results are visible data
  gaps, not zeros.
- Its records are metadata-only; raw telemetry and evidence remain in the
  detection tools and are referenced by hash/id.
- A future UI scorecard/dashboard is optional; the first implementation is the
  evidence contract plus `opengrc:detection:metrics` command.
- Changing the schema requires a new version; no field may be silently inferred
  from tool configuration.

## References

- ADR 0080 open detection and ransomware response
- `docs/operations/open-detection/behavioural-detection-metrics.md`
- `docs/integrations/behaviour-detection-validation.md`
- MITRE ATT&CK, MITRE D3FEND, NIST SP 800-61 Rev. 2

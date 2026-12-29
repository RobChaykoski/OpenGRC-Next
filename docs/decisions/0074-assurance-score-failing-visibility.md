# 0074 — Assurance score surfaces failing validations without changing its basis

Status: accepted
Date: 2026-12-29

## Context

ADR 0015 defines the assurance score as a component-visible view of review and
evidence quality. Confidence is derived from how evidence arrived, so a failed
validation still counts as a high-confidence validation result. That is useful
for explaining the evidence basis, but on the matrix and dashboard it produced
a high score next to a failing control: NIST SP 800-53 showed 91/100 while
three OPNsense checks were failing and open findings existed.

A reader can reasonably mistake the score for an operating-effectiveness
judgement if failures are only visible in the table below it. The score must
not hide a failed validation, and changing the confidence basis or weights
would silently change the methodology.

## Decision

1. The score keeps its ADR 0015 components and weights. Confidence remains a
   property of the evidence basis, not a verdict on the control.
2. `AssuranceScore` returns `counts.failing`: the number of required outcomes
   whose current validation status is `failed`.
3. The daily snapshot stores the same count with the other counts, so the trend
   history records it.
4. Every place that displays the score (assurance matrix and dashboard) shows
   the failing count when it is non-zero and uses a danger tone for the score
   card or ring.
5. The matrix status and gap report continue to show `Validation failing` and
   list the affected outcomes. Findings and remediation remain the action path.

## Consequences

- Operators see both the evidence/review score and the failed-validation count;
  they cannot read a high score as "no failures" without seeing the warning.
- The score still does not fall by itself when validation fails. A future
  effectiveness or control-health score would be a separate component with its
  own ADR and weights, not a hidden penalty here.
- Existing snapshots lack `counts.failing`; treat a missing key as unknown/zero
  for historical rows. New snapshots always include it.

## Alternatives considered

- **Lower confidence for failed validations.** Rejected: confidence describes
  how the evidence arrived; a failed deterministic rule is still high-confidence
  evidence, and changing it would make the quality component ambiguous.
- **Subtract points per failing outcome.** Rejected: an arbitrary penalty
  without a defined denominator or owner, and it would change historical scores
  without a migration.
- **Do nothing.** Rejected: a green 91/100 beside a failing firewall posture is
  misleading and violates the rule that failed validation must stay visible.

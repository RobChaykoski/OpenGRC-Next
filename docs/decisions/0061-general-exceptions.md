# 0061 — Exceptions share one register with a closed set of subjects

- Status: accepted
- Date: 2026-12-01

## Context

ADR 0024 scoped exceptions to policies for phase 1 and said control, vendor,
asset and risk exceptions were later, separate scopes with their own subject. It
rejected one generic polymorphic table "as a first step" and asked for deliberate
generalisation when the second real use case exists.

That use case exists. Controls are tested and waived, vendors are accepted with
compensating controls, assets are exempted from an agent, and risks carry a
dated deviation. Four hand-built copies of the same lifecycle would drift: the
expiry command, the self-approval rule and the register would each have to be
maintained four times.

## Decision

1. **One `exceptions` table and one `ExceptionRecord` model.** The table is
   renamed from `policy_exceptions`; existing rows are the first subject and are
   preserved. `policy_id` stays as a nullable compatibility column and mirrors
   the subject for policy-scoped rows.
2. **The subject is a closed list, not free-form polymorphism.** The allowed
   types are `Policy`, `Control`, `Vendor`, `Asset` and `Risk`
   (`ExceptionRecord::SUBJECT_TYPES`). Saving rejects a missing subject and any
   type outside the list. Adding a subject is a reviewed change with its own
   relation manager and tests, not a configuration toggle.
3. **Creation stays on the subject, the register stays global and read-only.**
   Each subject gets the same exception relation manager, which sets the morph
   keys from the relation. The **Entities → Exceptions** register lists every
   subject, its type, status, expiry and compensating controls, and cannot
   create, edit or delete.
4. **The lifecycle is shared.** Pending, Approved, Denied, Expired and Revoked;
   required justification, risk assessment and compensating controls; a
   different approver; a dated expiry; `opengrc:exceptions:expire` marks every
   approved exception past its date, regardless of subject.
5. **Policy exceptions keep their meaning.** A policy exception still waives a
   policy requirement. It is not a risk acceptance (ADR 0031) and does not
   replace a control exception where the requirement is a control.

## Consequences

- The register is one place for an approver or auditor to see every waiver.
- The expiry, approval and reporting behaviour is implemented once.
- `Control`, `Vendor`, `Asset` and `Risk` gain an **Exceptions** relation and the
  same form; the subject cannot be typed in by hand.
- The table rename is append-only and keeps existing rows. Rolling back discards
  exceptions created for the new subjects after this migration rather than
  converting them into policy exceptions.
- A reminder before expiry was added as a separate change
  (`opengrc:exceptions:notify`, daily at 07:05). Multi-step approval and evidence
  attachment on the exception itself are still separate changes, not blocked by
  this one.

## Alternatives considered

- **Four tables and four models.** Rejected: the same lifecycle, expiry job,
  register, tests and form would exist four times and drift. The subjects share
  the decision fields; the only difference is the requirement being waived.
- **Free-form polymorphic subject.** Rejected: `subject_type` would accept any
  model, including a user or an evidence record, which is exactly the unattached
  exception ADR 0024 forbids.
- **Keep policy exceptions and add a second register.** Rejected: two registers
  means no global answer to "what are we waiving today", and the expiry command
  would need to know about both.
- **Model the waiver as a risk acceptance.** Rejected: a waiver of a specific
  requirement and an accepted residual risk are different decisions with
  different owners and evidence (ADR 0031).

## References

- ADR 0024 — exceptions are scoped, approved and expire by default
- ADR 0031 — risk acceptance is a dated decision, not a mitigation note
- `docs/grc/exception-management.md` — lifecycle, register and limits

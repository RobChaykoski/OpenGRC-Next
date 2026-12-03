# Exception management

An exception is a formal, time-bound decision to accept a deviation from a
requirement. It is not a note that says "we know". It has a named requirement, a
reason, a risk assessment, compensating controls, a second person and an end date.

An exception is always scoped to the requirement it waives: a policy, control,
vendor, asset or risk. The same lifecycle and register apply to every subject;
there is no unattached exception. Risk acceptance is not an exception; it is a
treatment decision on a risk.

See ADR 0024 for the scoping and expiry decision and ADR 0061 for the shared
register.

## Lifecycle

| State | Meaning | Who acts |
|---|---|---|
| Pending | Requested, not yet decided | Requester, approver |
| Approved | Accepted for a defined period | Approver |
| Denied | Refused; the requirement still applies | Approver |
| Expired | The approved period ended | Scheduled command |
| Revoked | Withdrawn before expiry | Approver or programme lead |

Only **Approved** is an active waiver, and only while the effective date has
passed and the expiry has not. Everything else is a gap, not a pass.

## Required fields

| Field | Why it exists |
|---|---|
| Subject | The requirement being waived: policy, control, vendor, asset or risk |
| Name | A short, searchable identifier |
| Description | What the deviation is |
| Business justification | Why the deviation is necessary |
| Risk assessment | What exposure the deviation creates |
| Compensating controls | What reduces that exposure now |
| Requester | Who asked |
| Approver | Who accepted; must be a different person |
| Requested / effective / expiration dates | When the decision starts and ends |

An approval without a risk assessment or compensating controls is a note, not a
control. An approval without an expiry is an open-ended waiver; treat it as a
programme decision that needs an explicit record.

## Approval rules

- The approver must differ from the requester.
- Approval requires an expiration date. A far-future date is still a review date.
- The record is soft-deleted only for a correction; revoke or expire instead of
  deleting.
- Re-approval is a new decision with a new justification and a new date. Never
  roll a date forward silently.
- If the requirement is a control, record the exception on that control so the
  assurance view shows the gap. A policy exception does not waive a control
  requirement.

## The register

**Entities → Exceptions** is the cross-subject register. It shows the subject and
its type, status, expiry and compensating controls for every exception,
including soft-deleted records via the filter. It is read-only: request and edit
an exception on the policy, control, vendor, asset or risk that owns the
requirement, through that record's **Exceptions** relation.

Filters include status, scope, expiring in 30 days and expired. The list is the
review queue for an approver or auditor.

## Expiry enforcement

```bash
php artisan opengrc:exceptions:expire --dry-run
php artisan opengrc:exceptions:expire
```

The command marks approved exceptions past their expiration date as Expired. It
does not renew or extend anything. The scheduler runs it daily at 00:10.

If the scheduler stops, an expired exception can still read as Approved. That is
an operational gap: check the scheduler in `opengrc:doctor` or your monitoring,
not only the register.

## Expiry reminders

```bash
php artisan opengrc:exceptions:notify --dry-run
php artisan opengrc:exceptions:notify --days=7
```

The command notifies the requester and the approver in the notification bell when
an approved exception enters the reminder window (`EXCEPTION_REMINDER_DAYS`,
default 14 days, including the expiration day itself). It sends the exception
name, the subject and its type, and the date. Justification, risk assessment and
compensating controls stay on the record, so the reminder is not a second copy of
the evidence.

Each exception is reminded at most once per expiration date; changing the date
makes it eligible again. An exception with no requester or approver is counted as
unrouted and reported by the command rather than sent to a guessed recipient. The
scheduler runs the command daily at 07:05, after the 00:10 expiry sweep.

A reminder is not an extension. The expiry command still marks the record Expired
on the date, and re-approval is a new decision with a new justification and date.

## Review cadence

| Frequency | Activity |
|---|---|
| Weekly | Review pending requests; approve, deny or ask for missing evidence |
| Monthly | Review exceptions expiring in 30 days; confirm the compensating controls still operate |
| Quarterly | Confirm every active exception is still necessary; revoke what is not |
| Annually | Re-baseline the exception policy and approval thresholds |

## Evidence and audit

The exception record is evidence that a deviation was governed. It supports the
requirement it waives, and it is readable by an auditor without opening every
policy, control, vendor, asset or risk.

A complete package for an exception includes the request, the risk assessment,
the compensating controls, the approval, the expiry, and the evidence that the
compensating controls operated. A register with no evidence behind it proves only
that someone typed a justification.

## Common failures

| Symptom | Underlying problem | Fix |
|---|---|---|
| Permanent exceptions | Nobody owns the end date | Require an expiry; re-approve on a schedule |
| Self-approval | Approval is a formality | Enforce a different approver |
| "Compensating controls: monitoring" | No specific control or evidence | Name the control and link its evidence |
| Exceptions hidden in email | No register | Record every exception on its subject; link it to the requirement |
| Expired exceptions still approved | No scheduled enforcement | Run the expiry command and monitor it |
| Exception used instead of a risk acceptance | The decision is in the wrong record | Create a risk acceptance with an owner and expiry |

## Current limits

- Every subject uses the same lifecycle, but reminders before expiry are not
  sent; the register and the scheduled command are the current controls.
- There is no multi-step approval chain; the approver is a single, named person.
- The register does not attach evidence files; link the exception to an audit
  item or documentation until an exception evidence attachment exists.
- A control exception is recorded against the control, not against one
  implementation. Where two implementations differ, the exception must say which
  practice is being waived in its description.

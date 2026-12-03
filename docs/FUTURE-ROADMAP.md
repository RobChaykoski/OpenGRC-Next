# Platform roadmap: the nine pillars

This is a sequencing map, not a promise of dates. Each pillar that changes the
data model or authorization needs its own ADR before implementation. The rule is
the same throughout: build the record and the evidence trail first, then the
dashboards on top of it.

| Pillar | Current state | Next step | Boundary |
|---|---|---|---|
| Multi-tenancy | Single tenant; MSSP deployments use separate instances. ADR 0057 is proposed, not implemented | Accept ADR 0057, then build the tenant key, backfill, scopes, storage isolation and per-tenant settings as one change | Do not fake isolation with a nullable `tenant_id` |
| Strong RBAC/ABAC | Three roles (ADR 0007); dedicated policies where ownership or vendor isolation applies | ADR to replace or extend the three roles with scoped roles and attribute rules | Keep policies explainable; a matrix nobody maintains is not security |
| Immutable audit logs | Activity log plus an append-only, hash-chained audit ledger (ADR 0056); editable activity detail; daily verification with a persisted result and a dashboard signal | Extend coverage to write paths that bypass activity logging | Do not mix operational logs with the audit trail |
| Evidence chain of custody | Implemented for audit attachments, survey attachments, vendor documents, policy documents; daily verification of file hashes and chains | Extend to the remaining evidence surfaces | No delete; withdraw with a reason; supersede with new evidence |
| Regulatory control mapping | Importable standards, provenance register, reviewed control-to-control crosswalks (ADR 0042), canonical outcome coverage in the assurance matrix | Re-review crosswalks as standards revise; automatic matching by title or similarity is deliberately not built | Do not copy licensed framework text |
| Scenario injection engine | Not implemented | Define a scenario object (lab refs, required GRC state, acceptance checks) and inject state into a cohort instance | Labs run in OpenCyberRange; OpenGRC holds the governance state |
| Healthcare compliance packs | HIPAA Security Rule only | Author PHIPA/PIPEDA-oriented packs from public sources, with provenance | Content licensing and clinical review before shipping |
| Security analytics dashboards | Basic widgets and exports | Read models over risk, evidence, audit, and access events | A dashboard that shows records the viewer cannot open is a leak |
| Training and labs | Training design and skills exist | Scenario contracts, rubrics, and grading from OpenGRC state | Course content and lab runtime belong to OpenCyberRange (ADR 0002) |

## Sequencing

1. **Record integrity** — evidence ledger, migration checksums, immutable audit
   trail. Without this, the rest is a dashboard over unverifiable data.
2. **Scope and access** — tenant model, then scoped roles/attributes. Both are
   cross-cutting and should not be mixed with feature work.
3. **Regulatory content** — healthcare packs and standards revision, on top of the
   reviewed crosswalks that already exist, with licensing and clinical review.
4. **Scenarios and analytics** — scenario injection, then dashboards and cohort
   metrics over a stable record model.
5. **Labs** — authored and run in OpenCyberRange, referenced from scenarios.

## Differentiation features

These are the gaps most open-source GRC tools leave open. They are ordered by how
much evidence they produce for the learner, not by how easy they are to draw.

| Feature | Current state | What to build |
|---|---|---|
| Control testing | Test dates, a due/overdue report, owner reminders and opt-in escalation are built; nothing verifies that the test happened | Stamp the dates from completed audit items or a reviewer check; keep the test a record, not a status field |
| Exception management | One register with a closed subject list — policy, control, vendor, asset and risk — is built, and expiry reminders notify the requester and approver (ADRs 0024, 0061) | Campaigns: multi-step approval, evidence attachment and campaign reporting |
| Risk treatment plans | Mitigations carry a strategy and an implementation date only; residual scoring lives on the risk | Explicit plan: treatment, actions, owner, due date, cost, acceptance, evidence, review |
| Policy attestations | Versioned policy acknowledgements with current/stale derivation (ADR 0032) and per-implementation control attestations (ADR 0041) are built | Campaigns: batch launch, sampling, reminders and escalation across a population |
| Regulatory mapping | Reviewed control-to-control crosswalks with confidence, rationale and approval (ADR 0042); coverage by canonical outcome in the matrix | Re-review crosswalks when either standard is re-imported; do not match controls by title or similarity |
| Healthcare packs | HIPAA Security Rule only | PIPEDA and PHIPA-oriented control sets authored from public sources, with clinical/privacy review and provenance |

Framework licensing is a constraint, not a detail. ISO 27001/27701 and PCI-DSS
text is copyrighted; ship identifiers and mappings only if the licence allows it,
never the control text. PIPEDA/PHIPA are public law, but a usable control set is
authored content and needs review.

## Canadian regulatory context

- **PIPEDA** — consent, access/correction, breach reporting, retention.
- **Quebec Law 25** — consent, transparency, privacy officer, breach register.
- **PHIPA (Ontario) and provincial health statutes** — circle of care, lockbox,
  access/correction, breach reporting, retention.
- **PCMLTFA** — AML/KYC program, records retention, beneficial ownership.
- **OSFI** - B-13 technology and cyber risk, E-23 model risk (effective 1 May
  2027), and I-CRT. See `docs/grc/osfi-readiness.md`.
- **HIPAA** — applies only when handling US PHI as a covered entity or business
  associate; do not assume it applies to Canadian patients.

The evidence ledger supports the demonstrable part of these obligations. It does
not implement consent management, lockbox, or a breach register; those need
workflow objects and legal review.

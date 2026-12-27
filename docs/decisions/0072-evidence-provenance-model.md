# 0072 - Evidence is the centre: provenance, artifacts and reproducible assessment

- Status: accepted
- Date: 2026-12-27

## Context

A defensible compliance programme must be able to answer "how do you know?"
from a conclusion back to the exact observed bytes, the rule version and the
scope that produced it. The current OpenGRC model already has several of those
properties:

- `evidence_records` are append-only, canonicalised, SHA-256 hashed and
  idempotent (ADR 0009).
- Human attachments and the evidence ledger are append-only with a per-record
  hash chain (`EvidenceLedgerEntry`, `HasEvidenceLedger`).
- The audit ledger mirrors activity into a hash-chained ledger (ADR 0056).
- `control_validations` keep historical rule results and link to the evidence
  record that produced them; failed rules open findings.
- Canonical controls and reviewed `control_crosswalks` exist, as do assets,
  findings, risks, exceptions, attestations and the practice/language layers.
- Multi-tenancy is a deployment decision, not a nullable column (ADR 0057);
  new tables must not add speculative `tenant_id` columns.

A proposed broader model (twelve entities across context, evidence, assessment
and governance) makes a useful target, but copying it wholesale would duplicate
existing ledgers, add a second assessment engine, and pull in infrastructure
(MinIO, OpenSearch, Redis, OpenBao, PostgreSQL-specific tenancy) that the
single-runtime deployment does not require. This ADR records which parts are
adopted, which map to existing models, and the order for closing the real gaps.

## Decision

1. **Evidence stays the centre of the product.** Dashboards, scores, AI
   narratives and reports remain derived views; none of them is the system of
   record. An assessment must be reproducible from the evidence manifest, rule
   bundle version, scope snapshot and cutoff time recorded on the run.
2. **Collected facts and conclusions stay separate.** An `EvidenceRecord` is an
   observation and is immutable once accepted. An assessment result
   (`ControlResult`/existing `ControlValidation`) is a versioned interpretation
   of observations under a named rule. A result never edits or replaces the
   evidence that supports it; a new observation supersedes an old one and a new
   result records the new conclusion.
3. **A result points at evidence with a typed link.** Add a
   `control_result_evidence` join table (result, evidence, role:
   supports/contradicts/context/excluded, rationale). Keep a single primary
   evidence reference for compatibility until existing validation rows are
   backfilled.
4. **Version the assessment execution.** Introduce an `assessment_runs` table
   (profile/scope, started/completed, engine version, policy-bundle version,
   evidence cutoff, input manifest hash, trigger, initiated by) and link
   `control_validations` to it. Existing ad-hoc validation remains valid; a run
   is the reproducible envelope, not a second rule engine.
5. **Preserve original bytes as artifacts.** Add an `evidence_artifacts` model
   for raw or generated files (storage URI, media type, byte size, SHA-256,
   canonical SHA-256, compression, malware-scan status, quarantine status,
   retention/legal-hold status). Records reference artifacts; large files never
   live in relational payload columns. Existing private-disk attachments and
   ledger hashes are migrated/aliased rather than duplicated.
6. **Make time and provenance explicit.** Add `observed_at` (when the condition
   occurred, nullable when only collection time is known) alongside
   `collected_at` and `ingested_at`; add `provenance_status`
   (direct/imported/derived), `quality_status`
   (valid/incomplete/questionable/invalid), `integrity_status`, classification
   and retention policy references. Existing rows default to the conservative
   values (`direct` where connector-collected, `imported` for manifests and
   uploads, `valid` only where the collector validated the shape).
7. **Relationships are explicit and typed.** Add `evidence_relationships`
   (from/to evidence or asset/control, type such as observed_on, supports,
   contradicts, derived_from, corroborates, related_to, supersedes, optional
   valid-from/to, confidence and rationale). Inferred links carry a lower
   confidence and are never rendered as confirmed facts. `supersedes_id` remains
   for correction lineage.
8. **Source health affects confidence.** Source health is derived from
   `evidence_jobs` and stored on `evidence_sources` (last success/attempt,
   health status, collector version, configuration version). When a source is
   stale or failing, dependent controls become `unknown`/stale rather than
   retaining a passing result; an assessment records the source health snapshot.
9. **Governance decisions are separate records.** Management disposition
   (finding accept/reject, risk acceptance, exception approval, assessment
   override, evidence exclusion, legal hold) records actor, authority,
   timestamp, rationale, scope, supporting evidence, expiry/review date and
   previous decision. It does not silently turn a failed technical result into
   a pass. Existing exceptions, risk acceptances and approvals remain the
   subject-specific records; a decision view links them.
10. **Retention is explicit.** Add `retention_policies`, `legal_holds` and
    `deletion_jobs` for evidence/artifacts. Enforcement runs in scheduled jobs
    outside request paths and records audit events; legal holds take precedence.
11. **Assets use stable internal identity.** IP address and hostname are
    time-bounded external identifiers, never the primary key. Add an external
    identifier table or JSON map with valid-from/to so NAT/reassignment does not
    merge or split evidence. Existing `asset_tag`/`serial_number` remain the
    stable anchors.
12. **Canonical controls and reviewed mappings are the join point.** Internal
    canonical controls stay the assessment target; mappings to NIST/CIS/ISO/
    SOC 2/etc. carry a mapping type (equivalent, partially supports, related,
    informational), rationale and review timestamp. A technical mapping never
    implies complete framework compliance.
13. **Single tenant per deployment, with deployment options.** Do not add
    `tenant_id` columns as a side effect. A shared console is governed by ADR
    0057 and must land with its own scope, storage and test guarantees.
14. **Keep the runtime single and external services optional.** OpenGRC remains
    a Laravel/Filament PHP application. Object storage (S3/MinIO), PostgreSQL,
    search and secret services are supported deployment choices where already
    documented, not new mandatory dependencies in the repository or container
    (consistent with ADR 0068, 0069 and 0071).

## Mapping to current models

| Proposed entity | Current OpenGRC equivalent | Action |
|---|---|---|
| Asset | `assets` + `asset_tags`/identifiers | add time-bounded external identifiers |
| Source | `evidence_sources` + `evidence_jobs` | add health/collector/config fields |
| EvidenceRecord | `evidence_records` | add time/provenance/quality/classification fields |
| EvidenceArtifact | `file_attachments` + evidence ledger, private disk | add first-class artifact model and link |
| EvidenceRelationship | `supersedes_id`, ad-hoc links | add typed relationship table |
| Control | `controls`, `canonical_controls` | reuse; keep canonical outcomes |
| ControlMapping | `control_crosswalks` | add mapping type; reuse rationale/review fields |
| AssessmentRun | none (validations are ad hoc) | add run envelope and manifest hash |
| ControlResult | `control_validations`, `audit_items`, findings | link to run; add evidence-role join and freshness |
| Finding | `findings`, `discovery_findings`, `dlp_findings` | add state history; keep dedupe/occurrences |
| Decision | exceptions, risk acceptances, approvals | add unified decision record/view |
| AuditEvent | activity log + `audit_ledger_entries` | reuse hash-chained ledger |

## Implementation order

1. **Evidence integrity slice:** artifact table/storage reference, time fields,
   provenance/quality/classification/retention references, source health;
   migrations with conservative defaults and tests for immutability and
   negative authorization.
2. **Assessment slice:** assessment runs, evidence-role join, freshness and
   source-health propagation; wrap existing validation in runs without changing
   rule semantics.
3. **Governance slice:** typed evidence relationships, unified decisions,
   findings history, retention policies/legal holds/deletion jobs.
4. **First acceptance test:** ingest an OPNsense configuration snapshot,
   preserve and hash its original bytes, attach it to a firewall asset,
   evaluate one segmentation control in a versioned run, raise a finding, and
   generate a report whose conclusion traces to that exact artifact and rule
   version.

## Implementation note

Phase 1 is implemented: `evidence_artifacts` and
`evidence_retention_policies` exist, `evidence_records` carry `observed_at`,
`provenance_status`, `quality_status`, `integrity_status`, `classification`
and a retention reference, and `evidence_sources` carry health/last-attempt/
last-success fields updated by collection runners and importers. Existing rows
were backfilled conservatively and the append-only triggers remain in place.

Phase 2 is implemented: every validation entry point creates an
`assessment_runs` row with scope, engine version, evidence cutoff, input
manifest hash, policy bundle hash and execution status; `control_validations`
carry the run reference and a separate `freshness_status`; and
`control_result_evidence` links each result to its supporting or contextual
evidence. A stale/unhealthy source turns its dependent result `unknown` rather
than leaving a misleading pass. Legacy validation evidence links were
backfilled.

Phase 3 is implemented: `evidence_relationships` stores typed, time-bounded
links with confidence and rationale; `decisions` stores durable governance
decisions with actor, authority, scope, supporting evidence, expiry/review and
previous-decision lineage; `finding_histories` preserves every finding state
transition; `legal_holds` can target records or artifacts and take precedence
over retention; `deletion_jobs` plus `opengrc:evidence:retention` dispose only
expired stored artifact bytes while keeping the immutable evidence record and
hash. Scheduled disposal is opt-in via `EVIDENCE_RETENTION_SCHEDULED_APPLY`.

## Consequences

- Existing machine and human evidence paths keep working while the model gains
  provenance and reproducibility; no Big Bang rewrite of the evidence ledger.
- Additional tables and fields must be covered by authorization, tenancy and
  retention tests; some existing screens will show conservative defaults until
  connectors populate the new fields.
- Object storage, search or external secret services remain optional
  deployments; the default install stays a single PHP application with the
  existing SQLite/MySQL/PostgreSQL support.
- The tenant proposal in the source model is explicitly not adopted by this
  ADR; a future shared-instance feature must follow ADR 0057.

## Alternatives considered

- **Adopt the twelve-entity model with `tenant_id` everywhere and new
  infrastructure.** Rejected for now: duplicates existing evidence/validation/
  findings/ledger models, risks a second source of truth, and conflicts with
  ADR 0057 and the single-runtime boundary.
- **Do nothing.** Rejected: observed vs collected time, raw artifact
  provenance, evidence-role links and reproducible assessment runs are real
  audit gaps.
- **Add a separate evidence microservice.** Rejected: fragments the ledger and
  authorization model; the existing contracts and external report boundary
  (ADR 0071) already keep heavy rendering out of OpenGRC.

## References

- `docs/grc/evidence-standard.md`
- `docs/decisions/0009-continuous-control-monitoring.md`
- `docs/decisions/0056-audit-ledger.md`
- `docs/decisions/0057-multi-tenancy.md`
- `docs/decisions/0071-opnsense-reporting-service.md`

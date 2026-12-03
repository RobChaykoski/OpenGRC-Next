# 0062 - Posture inventory creates proposed registers, never approved ones

- Status: accepted
- Date: 2026-12-03

## Context

The posture client (`tools/posture-client/`) collects applications, AI runtimes
and AI models from a host and emits one `opengrc.posture/v1` JSON document. The
Application and AI model registers were previously manual or CLI-only. Discovery
should reduce that work without turning a scanner into an approver: a hostname,
an open port or a model file is a candidate, not a governance decision.

## Decision

1. **One contract per host.** The client emits `opengrc.posture/v1`; the ingest
   accepts one document at a time. Schema version is checked; an unknown schema
   is rejected before any write.
2. **Applications are proposed.** A discovered application is an organisation
   row with `status = Discovered`, `source = posture`, a stable `external_key`
   (the client's `applications[].key`), and no owner or vendor. The owner and
   vendor columns are nullable so discovery does not invent a person or a
   supplier. The row is linked to the reporting asset through
   `application_asset`, with first- and last-seen timestamps.
3. **AI models are proposed and unverified.** A discovered model is a
   `ModelArtifact` with `status = Proposed`, `provenance_status = unverified`,
   the asset, the serving runtime and the application that owns the runtime. The
   content digest is stored when the source provides one; no tensor data, file
   content or tokenizer vocabulary is stored.
4. **Re-ingest is idempotent and conservative.** Applications are matched on
   `(source, external_key)`, models on `(asset_id, external_key)`. A repeat
   updates `last_seen_at`/`last_scanned_at` and, while the model is still
   Proposed, its size and digest. It never overwrites a reviewed name, owner,
   status or approval.
5. **The inventory is evidence.** Each document is stored as a
   `posture-inventory` record through the evidence ledger, under one source
   named `Posture inventory`, with the asset resolved from the hostname. The
   record is append-only like every other evidence record.
6. **Dry run writes nothing.** `--dry-run` reports the counts and the asset
   resolution without touching the database.

## Consequences

- The Application and AI model lists fill themselves from hosts the client
  runs on, and a reviewer promotes or rejects entries later.
- A scanner cannot approve a model, assign an owner, or change a reviewed
  application. Those remain human actions with an audit trail.
- An inventory is a snapshot: re-running it adds evidence records rather than
  editing history.
- The client does not upload yet. The operator copies the JSON and runs
  `opengrc:posture:ingest`; an authenticated push endpoint is a later change.
- Discovery is only as good as the collector. A data directory proves the
  application existed, not that it runs or is supported.

## Alternatives considered

- **Auto-approve discovered applications and models.** Rejected: a port scan or
  a model file is not an approval, and approval is the governance record.
- **One row per host instead of per application.** Rejected: it makes the
  application list a host list and loses the common-control view.
- **Overwrite the row on every scan.** Rejected: it erases human review and
  makes the register churn with scanner noise.
- **Store the inventory only on the asset, not as evidence.** Rejected: the
  ledger is where a claim about a host belongs; an asset note is editable.

## References

- ADR 0059 - AI model artifacts are registered by format and provenance
- ADR 0009 - continuous control monitoring and the evidence ledger
- `tools/posture-client/README.md` - the client contract and field mapping
- `docs/integrations/posture-client.md` - the ingestion runbook

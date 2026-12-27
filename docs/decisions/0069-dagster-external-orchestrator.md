# 0069 - Dagster is an external data orchestrator, not an OpenGRC dependency

- Status: accepted
- Date: 2026-12-26

## Context

Dagster (`dagster-io/dagster`) is an Apache-2.0 Python orchestration platform for
declaring data assets, scheduling pipelines, and tracking lineage and
materialisations. It is actively maintained, supports Python 3.9-3.14, and ships
a webserver, daemon, CLI, a metadata store (SQLite for development, PostgreSQL or
MySQL for production), a React UI, and optional Helm/Kubernetes deployment.

Evaluated as a possible OpenGRC component, it does not fit:

- **Different job.** OpenGRC records controls, risks and evidence. Its scheduled
  commands and queue workers import frameworks, validate evidence, ingest drop
  folders and refresh assurance snapshots. Those are application jobs, not a
  Python data-asset DAG.
- **Different runtime and control plane.** Adding Dagster would introduce a
  second language runtime, scheduler, daemon, web UI, metadata database, RBAC
  model and secret store alongside the Laravel scheduler and queue workers that
  ADR 0054 and the existing connectors already rely on.
- **Existing boundaries point the same way.** ADRs 0011, 0020, 0054 and 0058 keep
  discovery, catalog, streaming and telemetry services outside the GRC request
  path. An orchestrator belongs outside for the same reason.
- **Licence fit is fine, deployment fit is not.** The core is Apache-2.0 and
  allowed by `docs/OSS-POLICY.md`; Dagster+ is a separate commercial offering.
  That makes it acceptable as a separately operated service, not as code or a
  runtime inside the OpenGRC container.

## Decision

1. **Do not add Dagster to OpenGRC's container, Compose stack, Composer, npm or
   CI dependencies.** OpenGRC keeps the Laravel scheduler and queue as its only
   job runner; GRC control logic stays in PHP.
2. **If an operator already runs Dagster, integrate only at the evidence edge.**
   A Dagster job may produce a normalised, hash-verified evidence file (for
   example an `opengrc.sensor-summary.v1` document or another existing import
   contract) and hand it to OpenGRC through the documented `opengrc:*` import
   command or drop folder. No shared database, no direct writes to OpenGRC
   tables, no Dagster credentials in the OpenGRC web container, and no
   synchronous call from a user request.
3. **Keep evidence contract tests in OpenGRC.** A new producer uses the existing
   schema and privacy limits; it does not require a Dagster-specific importer.
   The Hubble summary fixture and test added alongside ADR 0058/0060 are the
   pattern.
4. **Use Dagster in training only under OpenCyberRange.** Data-engineering and
   orchestration labs belong in the range; OpenGRC consumes any resulting
   governance evidence through the normal contract.

## Consequences

- OpenGRC stays a single-runtime PHP application with one scheduler and one
  queue. No new operational service, metadata database or RBAC surface is
  introduced.
- Customers who already operate Dagster can still feed governance evidence into
  OpenGRC without coupling uptime, credentials or upgrade cadences.
- OpenGRC does not offer Dagster lineage or data-asset graph features; those
  remain the external orchestrator's concern, and OpenGRC continues to own
  control outcomes and the evidence record.

# Dagster boundary

Dagster is an external data-pipeline orchestrator. It is not bundled with
OpenGRC, and OpenGRC does not run Python or Dagster's scheduler, daemon,
webserver or metadata database. See ADR 0069 for the decision.

## When to use it

Use Dagster only when an operator already runs it for data-platform,
analytics or extraction jobs that produce evidence for OpenGRC. Do not stand up
Dagster just to schedule OpenGRC's own imports and validations: the Laravel
scheduler and queue workers already own those jobs.

OpenGRC remains the system of record. Dagster owns job runs, asset lineage and
retry behaviour for the producer; OpenGRC owns the evidence record, control
status, findings and approvals.

## Evidence handoff

A Dagster job writes a normalised, privacy-bounded evidence file and its
SHA-256. The operator or a scheduled handoff imports the file with the existing
OpenGRC command or drop folder:

```bash
# Example: aggregate sensor summary produced by a Dagster job
php artisan opengrc:evidence:sensor-summary /srv/drop/hubble-summary.json \
  --sha256=<sha256-of-exact-file> \
  --source=Hubble \
  --control=A.8.16
```

Existing contracts that can be used without a Dagster-specific connector:

- `opengrc.sensor-summary.v1` via `opengrc:evidence:sensor-summary`
  (`docs/integrations/ai-agent-runtime.md`, ADR 0060)
- network posture documents via `opengrc:network:ingest` or its drop folder
  (`docs/integrations/network-posture.md`, ADR 0064)
- STIG and Nessus drop folders (`docs/integrations/stig-checklist.md`,
  `docs/integrations/nessus-patch.md`)
- streaming evidence through the signed push contract, not a direct database
  write (ADR 0054)

## Rules

- No shared database, no direct writes to OpenGRC tables, no Dagster credentials
  in the OpenGRC web container.
- No synchronous call from an OpenGRC user request to Dagster.
- Evidence files carry aggregate facts only: no raw flows, payloads, prompts,
  credentials, URLs or personal data. The importer schema enforces the
  whitelist; a Dagster job must not put secrets in its own logs, run metadata or
  job parameters either.
- The file hash proves bytes did not change after hashing; it does not prove who
  produced the file. Control status remains `Unknown` until a human or a
  validation rule decides what the evidence means.
- Keep Dagster out of OpenGRC's container and dependency locks. Apache-2.0 is
  licence-compatible, but it is a separate deployment with its own upgrade and
  security cadence.

## Training

Data-engineering and pipeline-orchestration exercises belong in OpenCyberRange.
If a lab uses Dagster, the lab's GRC evidence is mapped and imported through the
normal range event/evidence contract (ADR 0002), not by embedding Dagster in
OpenGRC.

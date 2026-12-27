# OPNsense reporting service boundary

This is the contract between an external **OPNsense reporting service** and
OpenGRC. See ADR 0071 for the decision.

## Boundary

```text
OPNsense (read-only API/collector)
        |
        v
opnsense-reporting service
  collect -> normalize -> analyze -> render -> export -> archive
  FastAPI + workers + private storage
        |
        |  report-request/v1  (from operator or scheduler)
        |  report-manifest/v1 + artifacts (to private drop/storage)
        v
OpenGRC evidence path (hash-verified summary, control link, findings)
```

OpenGRC does not run the reporting service, import its Python libraries, or
allow it to write GRC tables. The reporting service does not make compliance
decisions; OpenGRC rules and findings remain the authority for control status.

## Report types and formats

| Report type | Stage 1 | Stage 2 |
|---|---|---|
| Executive security summary | PDF, HTML | DOCX |
| Firewall rule audit | PDF, XLSX, CSV, JSON | DOCX |
| Network topology | SVG, PDF | PNG |
| Traffic analysis | PDF, XLSX, CSV | — |
| Threat intelligence | PDF, JSON, CSV | — |
| Device inventory | XLSX, CSV, JSON | — |
| Configuration audit | PDF, JSON | DOCX |
| Incident investigation | PDF, JSON | DOCX |
| Compliance assessment | PDF, XLSX | DOCX |
| Interactive dashboard | HTML | SVG, PNG |

Stage 1 is PDF, XLSX, CSV, JSON and HTML; SVG joins Stage 1 when topology is a
central feature. Stage 2 is DOCX, SVG, PNG and Markdown. Pandoc is optional and
does not run unless a real conversion needs it.

## Report request (producer: operator or scheduler)

```json
{
  "schema": "opengrc.report-request/v1",
  "request_id": "01JGF7A6Y8V7K2M4N9P3Q5R6S7",
  "requested_at": "2026-12-27T09:00:00Z",
  "requested_by": "operator@example.com",
  "report_type": "firewall-rule-audit",
  "formats": ["pdf", "xlsx", "csv"],
  "period": {
    "from": "2026-12-01T00:00:00Z",
    "to": "2026-12-31T23:59:59Z",
    "display_timezone": "Europe/Berlin"
  },
  "template": {
    "name": "opnsense-firewall-rule-audit",
    "version": "1.2.0"
  },
  "sources": [
    {
      "type": "opnsense-api",
      "device": "edge-fw-01",
      "base_url": "https://firewall.example"
    }
  ],
  "redaction": {
    "profile": "security-report-default",
    "remove_secrets": true,
    "remove_personal_data": true
  },
  "delivery": {
    "mode": "private-drop",
    "destination": "reports/2026-12/firewall-rule-audit"
  }
}
```

Rules:

- `request_id` is idempotency key. Re-submitting the same request must return
  the same report or a duplicate result, not create a second report.
- `period` is UTC; `display_timezone` is presentation only. Every timestamp in
  an artifact carries its timezone or is explicitly UTC.
- `template.version` identifies the exact template; changing a template creates
  a new version, not an in-place edit.
- `redaction.profile` is required before any export that can contain firewall
  rules, credentials, tokens, SNMP communities, personal data or internal
  hostnames.
- No request may contain credentials. The service reads source credentials from
  its own secret store; never put API keys in the request manifest or logs.

## Report manifest (producer: reporting service)

```json
{
  "schema": "opengrc.report-manifest/v1",
  "report_id": "01JGF7B2X9Z8M3N5P7Q1R2S3T4",
  "request_id": "01JGF7A6Y8V7K2M4N9P3Q5R6S7",
  "report_type": "firewall-rule-audit",
  "generated_at": "2026-12-27T09:02:11Z",
  "generator": {
    "name": "opnsense-reporting",
    "version": "0.1.0"
  },
  "period": {
    "from": "2026-12-01T00:00:00Z",
    "to": "2026-12-31T23:59:59Z",
    "display_timezone": "Europe/Berlin"
  },
  "template": {
    "name": "opnsense-firewall-rule-audit",
    "version": "1.2.0"
  },
  "sources": [
    {
      "type": "opnsense-network-posture",
      "id": "edge-fw-01",
      "captured_at": "2026-12-27T08:55:00Z",
      "sha256": "9f2c...64hex"
    }
  ],
  "artifacts": [
    {
      "format": "pdf",
      "path": "reports/2026-12/firewall-rule-audit/report.pdf",
      "mime": "application/pdf",
      "bytes": 184320,
      "sha256": "3a7d...64hex"
    },
    {
      "format": "xlsx",
      "path": "reports/2026-12/firewall-rule-audit/rules.xlsx",
      "mime": "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
      "bytes": 51200,
      "sha256": "c1e4...64hex"
    }
  ],
  "redaction": {
    "applied": true,
    "profile": "security-report-default"
  },
  "archived_at": "2026-12-27T09:02:14Z",
  "retention_until": "2027-12-27T09:02:14Z"
}
```

The manifest itself is hashed by the consumer/handoff record. A report without
source hashes, template version, generator version and artifact hashes is not
evidence-grade.

## Handoff to OpenGRC

The importer is implemented as
`php artisan opengrc:evidence:report-manifest`:

```bash
php artisan opengrc:evidence:report-manifest /path/to/manifest.json \
  --sha256=<sha256-of-exact-manifest-bytes> \
  --artifacts-dir=/path/to/report-artifacts \
  --control=A.8.16 \
  --asset=edge-fw-01 \
  --source="OPNsense reporting"
```

The command:

- validates `opengrc.report-manifest/v1` and every whitelisted field;
- requires a SHA-256 of the exact manifest bytes unless `--allow-unhashed` is
  explicitly passed (which stores low confidence);
- with `--artifacts-dir`, resolves every artifact path inside that directory
  and verifies each artifact's SHA-256 before writing anything;
- rejects unknown schemas, unsafe/duplicate artifact paths, invalid timezones or
  timestamps, and manifests where `redaction.applied` is not true;
- stores only the metadata summary as `report-manifest` evidence (no raw report
  content, firewall rules, logs or secrets), linked to the optional control and
  asset;
- creates the evidence source as a disabled `Report manifest` source and
  deduplicates by `report_id` (`--dry-run` writes nothing).

The reporting service still writes `manifest.json` and artifacts to private
storage or a private drop folder; the operator or a scheduler invokes the
command. It does not write GRC tables directly and there is no push endpoint
for report manifests yet. OpenGRC stores the summary, source references,
template/generator version, report period, hashes and the artifact references;
raw artifacts stay in the reporting service's private store.

## Security and retention checklist

- SSO via Authentik (or equivalent) in front of the reporting UI/API; role
  checks on every report and artifact download.
- Report artifacts stored on private storage with explicit retention; no public
  links, no trust-center publication by default.
- Redact credentials, API keys, SNMP communities, pre-shared keys, certificates,
  unnecessary personal data and internal hostnames where the report does not
  need them.
- Templates are code-reviewed and versioned; never compile user input as a
  Jinja template. Disable arbitrary URL/asset fetching in WeasyPrint/Playwright
  unless explicitly allowlisted.
- Run rendering workers with no privileges and no access to the OpenGRC
  database or secrets; credentials for OPNsense are read-only and scoped.
- Keep UTC timestamps in data and storage; convert to the requested display
  timezone only at render time.
- Record report generation, exports, downloads, redaction profile and deletion
  in an audit log with the operator identity.
- PDF/XLSX/DOCX are active-content-capable formats: treat them as sensitive,
  scan or restrict downloads according to the deployment policy.

## Limits

- OPNsense is still a read-only source; the reporting service never writes
  firewall rules or changes configuration.
- The reporting service does not decide control status; a report shows facts and
  may link to OpenGRC findings, but a human/rule owns compliance judgement.
- PNG screenshots depend on the browser runtime (Playwright); keep it in the
  reporting container, not in OpenGRC.
- Traffic analysis needs a flow/metric source beyond OPNsense API; do not
  invent it from firewall rules.

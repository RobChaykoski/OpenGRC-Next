# 0071 - OPNsense reporting is a separate rendering service

- Status: accepted
- Date: 2026-12-27

## Context

A comprehensive OPNsense reporting offering needs a single export engine with
multiple adapters: PDF (WeasyPrint), XLSX (openpyxl), CSV/Pandas, JSON, HTML
(Jinja2), DOCX (python-docx), SVG (Graphviz), PNG (Playwright), Markdown and
optional Pandoc conversion. Those engines have no place on the OPNsense
firewall and no place in the OpenGRC PHP application.

OpenGRC already owns the governance side of the same data:

- ADR 0064: `opnsense_network_posture.py` produces `opengrc.network-posture/v1`
  facts; OpenGRC evaluates versioned rules and raises findings.
- ADR 0009/0008: evidence is append-only, hashed and hash-chained.
- ADR 0016: evidence packs index evidence; they do not export raw payloads.

If each report format recalculated rules, traffic statistics and findings, the
same number would exist in several places and drift. If the reporting engines
lived inside OpenGRC, the community edition would acquire a Python/Node
runtime, browser screenshot stack, font/system libraries and a second queue.

## Decision

1. **Build OPNsense reporting as a separate deployment**, for example
   `opnsense-reporting`: FastAPI + background workers + private report storage.
   Do not install report engines on OPNsense and do not add FastAPI or the
   Python document libraries to the OpenGRC repository or container.
2. **Separate the pipeline stages** — collect, normalize, analyze, render,
   export and archive. OpenGRC owns control decisions, findings and governance
   evidence; the reporting service owns operational charts, topology and
   export artifacts.
3. **Use one renderer with format adapters.** Stage 1 exports are PDF, XLSX,
   CSV, JSON and HTML; SVG moves to Stage 1 when network topology is a central
   feature. Stage 2 adds DOCX, PNG and Markdown; Pandoc is optional and only
   where a real conversion needs it.
4. **Use one request and one manifest contract** (`opengrc.report-request/v1`
   and `opengrc.report-manifest/v1`, documented in
   `docs/integrations/opnsense-reporting.md`). A report manifest records the
   report type, period, UTC timestamps, display timezone, source hashes,
   template version, generator version, redaction state and the SHA-256 of
   every artifact.
5. **Hand off at the edge, never through a shared database.** The reporting
   service writes artifacts and a manifest to private storage or a drop folder.
   OpenGRC imports only the hash-verified summary/manifest through an existing
   evidence contract or a future dedicated command; it never lets the reporting
   service write GRC tables directly.
6. **Protect the reporting surface like any other sensitive system.** Authentik
   or an equivalent SSO gates the UI/API; reports carry access controls,
   redaction of credentials/secrets/unnecessary personal data, explicit
   retention, and sanitised templates that cannot execute user input or fetch
   arbitrary URLs during rendering.

## Consequences

- OpenGRC stays a single-runtime PHP application and keeps one ledger of
  evidence; the OPNsense firewall stays a read-only data source.
- One reporting service produces every format from one calculation, so PDF,
  XLSX and JSON cannot disagree.
- Operators must run and back up one more container/service, with its own SSO,
  queue, storage and retention policy.
- A new OpenGRC importer is still a separate slice: the contract is recorded
  here, and the existing hash-verified evidence path remains the fallback
  until that command exists.

# 0066 - STIG checklists are ingested as artefacts; OpenRMF is a reference, not a dependency

- Status: proposed
- Date: 2026-12-05
- Implementation: slice 1 (`.ckl` and XCCDF parse, ingest, private archive,
  benchmark-scoped rule import) and the `.nessus` patch importer are in place;
  the OpenRMF adapter is not.
- Related: ADR 0003 (framework provenance), ADR 0009 (continuous monitoring),
  ADR 0019 (forensic evidence), ADR 0024 (exceptions), ADR 0035 (SARIF import),
  ADR 0038 (CSET import), ADR 0041 (attestation), ADR 0042 (control crosswalk),
  ADR 0054 (streaming evidence contract), ADR 0062 (posture inventory),
  ADR 0064 (network posture)

## Context

OpenGRC can hold a NIST control, an implementation, an owner and machine
evidence, and can turn a measurement into a verdict through
`ControlValidationRule` and `ControlValidation`. It cannot read the artefact that
most US federal and defence programmes actually produce: a DISA STIG checklist
(`.ckl`), a SCAP/XCCDF result, or a Nessus ACAS patch scan.

That gap is already visible in the product, not just missing:

- `config/framework_scoping.php` names DISA STIG and Nessus as evidence sources
  for `CTRL-VULN-001` and `CTRL-NET-002`.
- `EvidenceSourceType` already has a `Nessus` case and no importer behind it.
- ADR 0064 calls DISA STIGs a public-domain benchmark source and says CIS
  content is licensed and must not be redistributed.
- The capability map in `docs/grc/README.md` lists no STIG capability; the gap is
  now item 16 there.

OpenRMF OSS (`github.com/Cingulara/openrmf-docs`, GPL-3.0) is the most complete
open implementation of the workflow around those files. It is worth assessing as
an integration source because it is the tool a STIG team is most likely already
running.

### How the artefact is produced

The manual path is well described by Tutela's own tutorial and is still the
default in many programmes: download the STIG zip from `public.cyber.mil`,
`File -> Import STIG` in the STIG Viewer, `Checklist -> Create Checklist`, then
open each `V-xxxxxx` rule and set the status, comment and finding details, saving
as you go. One checklist is created per benchmark per host, so a single server
produces a Windows, a .NET, a browser and a firewall checklist. When DISA
publishes a new release, the assessor copies the previous answers into the new
checklist by hand. A SCAP scan shortens the mechanical part, but it covers only
the subset of rules the benchmark automates; the rest is still reviewed by a
person. That is the artefact OpenGRC has to be able to read: a finished `.ckl`,
sometimes with a scan behind it and sometimes entirely manual.

### What OpenRMF OSS actually is

- **Version and health.** v1.14.01, published 2026-05-11. Most repositories were
  last pushed 2026-05-23 and the template API 2026-08-23; nothing is archived.
  Sole-maintainer project with a small commercial sibling (OpenRMF
  Professional).
- **Shape.** ASP.NET Core (.NET 8) microservices behind NGINX, five separate
  MongoDB 7 instances (checklist, score, template, audit, report), NATS for
  eventual consistency and request/reply, Keycloak with its own Postgres, and
  Grafana/Prometheus for metrics. The shipped compose file defines more than
  twenty containers. A Helm chart and Kubernetes manifests also exist.
- **Services and routes.** `openrmf-web` plus read/save (`/api/read`), scoring
  (`/api/scoring`), compliance (`/api/compliance`), controls (`/api/control`),
  reports (`/api/report`) and audit (`/api/audit`), with NATS clients for each
  write path.
- **Ingest.** `.ckl` checklists (STIG Viewer, including the v3 combined layout
  and Evaluate-STIG ordering quirks), XCCDF SCAP results from DISA, Nessus and
  OpenSCAP, and `.nessus` patch scans. A SCAP result is matched against one of
  400+ bundled DISA templates and turned into a checklist automatically.
- **Data model.** One `Artifacts` document per checklist holding the parsed
  `CHECKLIST` (`ASSET`, `STIGS.iSTIG.STIG_INFO`, `VULN[]` with `STIG_DATA`
  name/value pairs, `STATUS`, `FINDING_DETAILS`, `COMMENTS`,
  `SEVERITY_OVERRIDE`, `SEVERITY_JUSTIFICATION`) **and the full
  `rawChecklist` XML inline**, keyed by system group, host, STIG type, release
  and version.
- **Derived data.** A `Scores` document with twelve counters (CAT I/II/III ×
  Open, Not Applicable, Not a Finding, Not Reviewed); a flattened
  `VulnerabilityReport` per vulnerability; an `ACASScanReport` per Nessus
  plugin; and a compliance rollup that maps STIG findings to NIST 800-53 major
  controls through DISA CCIs, filtered by Low/Moderate/High and PII.
- **Exports.** CKL back out, colour-coded XLSX, a POA&M, a Risk Assessment
  Report and a Test Plan in XLSX, and a Nessus patch summary.
- **Auth and defaults.** JWT bearer from Keycloak realm `openrmf`, roles
  Administrator/Editor/Reader/Assessor. There is no machine client in the
  services: the UI obtains a browser token, and the only machine-facing entry
  point is the separate `openrmf-ext-api-score` service, a 2020 proof of
  concept that expects a Kong gateway to terminate key auth and can do nothing
  but score a posted raw checklist. CORS is `AllowAnyOrigin`, JWT metadata
  validation is off by default, and the initialisation scripts ship well-known
  database passwords.

### What OpenGRC would need from it

Not a checklist store, a score, or a report. Three things only: the STIG rule
result per host, the rule's CCI references, and the benchmark identity
(type, version, release). Everything else OpenRMF holds is either a UI concern
or a record OpenGRC already keeps better (implementation, owner, risk,
exception, finding).

## Decision

1. **No OpenRMF code, MongoDB fixture or bundled template enters this
   repository.** It is GPL-3.0; under `docs/OSS-POLICY.md` it may run as a
   separate deployment and be called over HTTP, the same boundary as the
   discovery engine (ADR 0018). Copying a parser or a collection dump across the
   boundary would need a licence review and is not part of this decision.

2. **OpenRMF is not a required service.** OpenGRC must ingest STIG evidence on a
   host with no MongoDB, NATS, Keycloak or .NET runtime. A compliance platform
   that cannot read a `.ckl` without a multi-container sidecar has moved its
   dependency problem into the customer's environment.

3. **OpenGRC reads the artefacts, not the product.** `.ckl`, XCCDF and `.nessus`
   are public, documented formats produced by DISA's STIG Viewer, the SCAP
   scanner, Evaluate-STIG, OpenSCAP and Nessus. The input is the file the
   assessor already has. The first slice is a local file ingest for `.ckl`; a
   directory and a scheduled run follow, and XCCDF and `.nessus` are separate
   parsers with their own fixtures.

4. **One normalised document, one record per capture.** A `opengrc.stig/v1`
   document describes one host against one benchmark version and release, with
   a capture time and a SHA-256 of the source file. The importer writes one
   evidence record per `(asset, benchmark, version, release, capturedAt)` and is
   idempotent on that key plus the file hash. Re-importing the same file changes
   nothing; importing a newer capture adds a record.

5. **Ingestion is not the verdict.** A CKL status is a fact about one check, not
   a statement about a control:

   | CKL status | Fact | Effect on a control |
   |---|---|---|
   | NotAFinding | pass | supports `Effective` only if every required rule in the pack passes |
   | Open | fail | opens a finding; `Failed` |
   | Not_Applicable | not applicable | recorded and excluded from the denominator |
   | Not_Reviewed | unknown | `Unknown`; never counted as a pass |

   The status is mapped by a versioned rule pack, as in ADR 0064, so a rule
   change re-evaluates history instead of rewriting it.

   Two consequences follow. Coverage is rules present over rules in the
   benchmark: a SCAP-only import covers a subset, and rules the scan never
   touched are `Unknown`, never silently omitted. And a CKL does not reliably
   record whether a status came from a scan or from a person. Where the operator
   supplies the origin the importer records it; an unattributed checklist is
   attestation-level evidence (ADR 0041), not a machine measurement, and the
   control outcome reflects that.

6. **The rule-to-control link is carried by the checklist, the mapping is
   reviewed.** Each CKL `VULN` carries `CCI_REF` entries. CCI to NIST 800-53 is
   imported as a versioned, provenance-registered data set (DISA publishes the
   CCI list; NIST 800-53 is public domain) and reviewed like any other crosswalk
   under ADR 0042. A rule with no CCI, or a CCI with no reviewed control, is
   stored unlinked and counted in the import report. Nothing is guessed from
   title similarity.

7. **A severity override is evidence, not a decision.** `SEVERITY_OVERRIDE` and
   its justification are stored as a fact. A reduction that changes a control
   outcome must be a scoped, approved, expiring `ExceptionRecord` (ADR 0024),
   not a field an assessor can set in the source file. Importing an override
   never closes a finding.

8. **Raw checklists stay private.** A CKL can carry `MARKING` banners, host
   names, addresses, MAC addresses and free-text `FINDING_DETAILS` that describe
   a system's configuration. The original file is stored in the private evidence
   store, hashed and append-only. The record payload carries the benchmark
   identity, counts, rule identifiers and statuses; it does not copy finding
   text, comments or raw XML into a table that the UI renders. This is the same
   rule ADR 0019 applies to forensic content and ADR 0064 applies to device
   configuration.

9. **STIG content is not redistributed.** Rule text, check content and fix text
   remain in the customer's file. Only the CCI list and the control identifiers
   ship, with provenance. CIS Benchmarks stay a customer-supplied local pack
   (ADR 0064).

10. **An OpenRMF adapter is optional, separate and last.** If a team wants to
    pull from a running OpenRMF instead of exporting CKLs, the adapter is a
    separately invoked tool that authenticates to Keycloak, reads the read and
    scoring APIs, and emits the same `opengrc.stig/v1` document. It is not a
    scheduled connector inside the application, not a deployment prerequisite,
    and it does not receive the inline `rawChecklist` unless the operator asks
    for it.

11. **Do not rebuild the parts that are not GRC.** No checklist editor, no
    bundled template library, no SCAP-to-checklist template matching, no CKL
    round-trip, no STIG score dashboard. A team that needs the full checklist
    lifecycle keeps OpenRMF and imports the finished CKL. OpenGRC's job is the
    record that the check happened, which control it evidences, who owns the
    failure and when it is due.

12. **Do not clone the POA&M, RAR or test-plan exports.** OpenGRC already has
    findings, remediation tasks, a risk register and document templates. A
    "POA&M" here is a view over those records, not a second spreadsheet format
    with its own semantics.

## Consequences

- A government or defence programme can bring the checklist it already
  produces and get a control-level finding, an owner and a due date without
  adopting a second platform.
- `CTRL-VULN-001` and `CTRL-NET-002` stop advertising STIG evidence that the
  product cannot read, once the importer lands.
- The dependency surface stays small: a parser, a data set and a rule pack,
  all reviewable in this repository.
- We take on parser maintenance: CKL v1 and STIG Viewer v3 combined layouts,
  Evaluate-STIG ordering, status spelling variants, and DISA's quarterly
  benchmark revisions. Each needs a fixture and a test, not a manual check.
- Mapping coverage will be partial at first. A benchmark whose rules have no CCI
  produces unlinked evidence, and the report says so rather than showing
  coverage the programme does not have.
- A partially covered control stays `Unknown`: one passing STIG rule does not
  make an 800-53 control effective, and a control with no applicable STIG rule
  is not tested by this source at all.
- We do not get OpenRMF's strongest feature, automatic checklist creation from a
  SCAP scan. That is template curation tied to DISA's release cycle, and
  replicating it would make OpenGRC a STIG tool with a GRC module attached.
- OpenRMF's audit trail remains OpenRMF's. Imported evidence proves what the
  file said at capture time; it does not prove who edited the checklist
  afterwards. Preserve the source file's hash so that distinction survives.

## Alternatives considered

- **Require OpenRMF as a companion deployment.** Rejected: it makes a
  single-maintainer .NET/MongoDB/NATS stack, with GPL obligations and weak
  machine-auth defaults, a prerequisite for a compliance record. The support
  and security surface is larger than the feature.
- **Poll the OpenRMF read API from a scheduled connector.** Rejected for the
  first slice: there is no in-app machine client, the documented alternative is
  a Kong gateway in front of a scoring-only proof of concept, and the read API
  returns an inline `rawChecklist` that may be marked or sensitive. Worth
  revisiting as the optional adapter in decision 10.
- **Vendor or fork the CKL/XCCDF parsers.** Rejected: GPL code in an AGPL
  application is a licensing review, and a fork we must maintain is worse than a
  parser we wrote against a public schema.
- **Treat STIG results as a scanner score on the asset.** Rejected: a CAT I count
  is not a control state, cannot be approved, and does not open a finding with
  an owner.
- **Import only the OpenRMF compliance rollup.** Rejected: it is per system
  package at major-control granularity, so it cannot evidence a control
  enhancement, and it hides which check failed.

## References

- `https://github.com/Cingulara/openrmf-docs` - README, `architecture/README.md`,
  `docs/checklists.md`, `docs/scapscans.md`, `docs/patchscan.md`, `docs/whatsnew.md`
- `https://cingulara.github.io/openrmf-docs/scapscans.html` - the published SCAP
  and checklist workflow
- `https://medium.com/@dgould_43957/how-to-use-disa-stig-viewer-tool-907358d17cea`
  - Tutela's STIG Viewer walkthrough and its manual steps
- `openrmf-api-read` - `Models/Checklist/*`, `Classes/ChecklistLoader.cs`,
  `Controllers/UploadController.cs`, `Controllers/ReadController.cs`
- `openrmf-api-scoring` - `Models/Score.cs`, `Controllers/ScoreController.cs`
- `openrmf-api-compliance` - `Classes/ComplianceGenerator.cs`,
  `Models/NISTtoCCI/CciItem.cs`
- `openrmf-docs/scripts/nginx.conf` - the public API surface
- `openrmf-docs/scripts/docker-compose.yml` - the container inventory
- `openrmf-docs/database/README.md`, `scripts/initialize*.js` - collections
- `openrmf-ext-api-score` - the Kong-gated scoring proof of concept
- `config/framework_scoping.php` - the STIG and Nessus evidence claims
- `app/Enums/EvidenceSourceType.php` - the `Stig` and `Nessus` source types
- `app/Services/Network/NetworkPostureIngestor.php` - the ingest pattern this
  follows
- `app/Services/Stig/CklParser.php`, `app/Services/Stig/StigIngestor.php` - the
  slice 1 implementation
- `app/Console/Commands/IngestStigChecklist.php` - the ingest command
- `app/Console/Commands/ImportStigRules.php` - the benchmark-scoped rule import
- `config/stig.php` - schema, limits and the partial CCI mapping seed
- `docs/integrations/stig-checklist.md` - the runbook and its limits
- `tests/Fixtures/stig/ws2022-mini.ckl` - the synthetic Windows Server 2022
  fixture
- `docs/decisions/0064-network-posture-evidence.md` - facts not verdicts,
  versioned rules, no benchmark redistribution
- `docs/OSS-POLICY.md` - the GPL separate-deployment boundary

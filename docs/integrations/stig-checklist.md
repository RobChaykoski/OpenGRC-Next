# STIG checklist evidence

OpenGRC reads a DISA STIG Viewer checklist (`.ckl`) or an XCCDF SCAP result and
turns it into control evidence. It does not replace OpenRMF, and it does not edit
checklists: the STIG Viewer, the SCAP scanner or OpenRMF remains the tool that
produces the file. See
`docs/decisions/0066-stig-checklist-evidence-ingestion.md` for why.

## Flow

1. An assessor exports a `.ckl` from the STIG Viewer (or from OpenRMF), or a
   scanner writes an XCCDF result.
2. `php artisan opengrc:stig:ingest <path>` detects the format, resolves or
   proposes the asset, and writes one append-only evidence record per host.
3. `php artisan opengrc:stig:rules:import` creates one benchmark-scoped rule per
   mapped control.
4. A validation rule evaluates the per-control summary and opens a finding when
   a mapped control has a failure.
5. A combined checklist with several different benchmarks (for example a STIG
   Viewer v3 export for one host) writes one evidence record per benchmark; the
   external id, slug and rules stay scoped to each benchmark.
6. The original file is kept in private storage by content hash.

## What the checklist parser reads

| Element | Used for |
|---|---|
| `ASSET/HOST_NAME`, `HOST_FQDN` | Asset identity. One of them is required. |
| `ASSET/HOST_IP`, `HOST_MAC`, `MARKING` | Recorded on a newly proposed asset and in the payload. |
| `STIG_INFO` `title`, `version`, `release` | Benchmark identity. `title` is required. |
| `STIG_INFO` `last-modified` | Capture time when it parses; otherwise the file's modification time. |
| `VULN/STIG_DATA` `Vuln_Num`, `Rule_ID`, `Severity` | Per-check facts. |
| `VULN/STIG_DATA` `CCI_REF` (repeated) | The only link to a NIST control. |
| `VULN/STATUS` | The result of the check. |
| `VULN/SEVERITY_OVERRIDE`, `SEVERITY_JUSTIFICATION` | Kept as a fact, with the assessor's justification. |

Rule titles, discussion, check and fix text, finding details and comments are
**not** stored in the record. They stay in the archived file.

## What the scan parser reads

An XCCDF result carries the benchmark definitions and one `TestResult` per
target. The parser reads:

| Element | Used for |
|---|---|
| `Benchmark/title`, `version` | Benchmark identity. The title is matched against `config/stig.php`, including aliases. |
| `Benchmark//Rule/@id`, `@severity`, `ident` | Severity, CCI references and the STIG `V-` identifier for each rule. |
| `TestResult/target` | Asset identity. One record per target; `host:port` keeps the host. |
| `TestResult/@end-time`, `@start-time` | Capture time. |
| `TestResult/rule-result/@idref`, `result` | The evaluated rules and their results. |
| Count of `Rule` vs `rule-result` | Coverage, recorded in the payload. |

| XCCDF result | Stored as | Effect on a control |
|---|---|---|
| `pass`, `fixed` | `not_a_finding` | A pass |
| `fail` | `open` | A failure |
| `notapplicable` | `not_applicable` | Excluded from the denominator |
| `notchecked` | `not_reviewed` | Unknown, never a pass |
| `unknown`, `error`, `informational` | `unknown` | Unknown, counted in the report |

A rule the scan did not evaluate is simply absent from the record and stays
`Unknown` when a control is evaluated. The payload records
`coverage.benchmark_rules` and `coverage.scanned_rules`, so a subset scan is
visible as a subset. A file whose root is a bare `TestResult` is rejected: the
rule definitions, severities and CCI references live in the `Benchmark`.

## Status is a fact, not a verdict

| CKL status | Stored as | Effect on a control |
|---|---|---|
| `NotAFinding` | `not_a_finding` | A pass |
| `Open` | `open` | A failure |
| `Not_Applicable` | `not_applicable` | Excluded from the denominator |
| `Not_Reviewed` | `not_reviewed` | Unknown, never a pass |
| anything else, including blank | `unknown` | Unknown, counted in the report |

A `SEVERITY_OVERRIDE` does not change the status and never closes a finding. If a
reduction changes a control outcome, it belongs in a scoped `ExceptionRecord`
with an expiry, not in the checklist.

## Scheduled directory ingest

An assessor host copies `.ckl`, `.xml` or `.xccdf` files into the private drop
folder and the scheduler ingests them, or run the command yourself:

```bash
php artisan opengrc:stig:ingest:dir --dry-run
php artisan opengrc:stig:ingest:dir
php artisan opengrc:stig:ingest:dir --path=/srv/drop --limit=50 --json
```

Defaults in `config/stig.php`:

| Path | Default |
|---|---|
| Incoming | `storage/app/stig/incoming` (`STIG_INCOMING_PATH`) |
| Processed | `storage/app/stig/processed` (`STIG_PROCESSED_PATH`) |
| Failed | `storage/app/stig/failed` (`STIG_FAILED_PATH`) |

Behaviour:

- Only regular `*.ckl`, `*.xml` and `*.xccdf` files are read. A symlink is
  skipped, and a file over the 25 MB cap is rejected without being parsed.
- The extension selects the parser: `.ckl` is a checklist; `.xml`/`.xccdf` is
  an XCCDF scan. Use `--origin=manual|scan` to attribute the files; otherwise a
  checklist stays unattributed and a scan defaults to `scan`.
- A successful file moves to `processed`; a bad file moves to `failed` with a
  `.error.txt` sidecar. The command exits non-zero if any file failed.
- A lock stops two runs from processing the same file. A missing incoming
  directory is a no-op, so the schedule can ship before the first checklist.
- `--dry-run` reads and validates but does not write or move.
- There is no push endpoint. The transport stays the operator's (a mounted
  folder, `scp`, or an assessor-host timer).

The scheduler runs it every 15 minutes in `app/Console/Kernel.php`.

## What is stored

One record per `(asset, benchmark, capture)`, with `evidence_type =
stig-checklist`. The payload holds:

- `schema`, `origin`, `benchmark`, `asset`, and the source file's name, SHA-256,
  size and whether it was archived;
- `counts` and `severity` totals;
- `controls`: for each mapped NIST control, the number of passing, failing,
  unknown and not-applicable checks;
- `unlinked`: how many checks and which CCIs had no reviewed mapping;
- `checks`: per-rule identifiers, severity, status and CCI references;
- `mapping`: the CCI list provenance used at ingest.

The record status is `Unknown`. Ingestion is not the verdict; a rule is.

## Identity and idempotency

The external id is:

```
stig:<hostname>:<benchmark-slug>:<version>-<release>
stig:<hostname>:<benchmark-slug>:<version>-<release>:xccdf
```

The `:xccdf` suffix keeps a scan and a checklist for the same host and
benchmark as separate units. Merging them by "latest" would let a partial scan
erase manual results; as separate units, a failure in either fails the control.

Re-ingesting the same content is a no-op: the source, the external id and the
canonical payload digest identify the record. Copying the file or touching its
timestamp does not create a second record. A newer capture (a changed status or
timestamp) appends a record; the validator reads the latest one per unit.

## Mapping to controls

A CKL carries `CCI_REF` per check; XCCDF carries `ident` elements. OpenGRC maps
CCI to a NIST SP 800-53 Rev. 5 base control from
`resources/data/disa-cci-controls.csv`, generated by `scripts/cci-to-csv.php`
from DISA's CCI list (2025-09-19).

- 3,835 of 5,137 CCIs reference exactly one base control in Rev. 5 and are
  mapped. The other 1,302 have no Rev. 5 reference and are not mapped.
- Base controls only. An enhancement (`AC-2(1)`) is not separately evidenced; the
  CCI maps to `AC-2`.
- Installation additions or reviewed corrections go in `config/stig.php` under
  `cci_controls` and are merged with the file.
- A CCI in neither source is left unlinked and counted. It is never guessed from
  a rule title.
- Control codes must exist in the imported `NIST-800-53r5` standard. Import the
  framework before relying on coverage.
- Regenerate with `php scripts/cci-to-csv.php path/to/U_CCI_List.xml`, then update
  the version, counts and generated date in `config/stig.php`.

## Importing rules

`opengrc:stig:rules:import` reads the same CCI map and writes one rule per
control, scoped to the benchmark slug:

```bash
php artisan opengrc:stig:rules:import ws2022 --dry-run
php artisan opengrc:stig:rules:import ws2022
```

- The rule matches `evidence_type = stig-checklist` **and** the benchmark slug,
  so a Windows rule never evaluates a Linux checklist.
- Importing is idempotent. A changed definition disables the old rule and writes
  a new version; a bumped `pack_version` alone does not.
- A control that has not been imported from the standard is skipped and listed.
  It is not guessed.
- The benchmark list and slugs live in `config/stig.php`; the slug is also
  written into each evidence record, so changing it is a new evidence identity.

## Evaluating a control

A rule names the evidence type and benchmark, and asserts on the summary. For
`SI-10`:

```json
{
  "match": {
    "evidence_type": "stig-checklist",
    "benchmark_slug": ["windows-server-2022-security-technical-implementation-guide"]
  },
  "assert": [
    { "path": "controls.SI-10.failed", "op": "eq", "value": 0 },
    { "path": "controls.SI-10.unknown", "op": "eq", "value": 0 }
  ]
}
```

A missing path evaluates as `Unknown`, so a benchmark that does not carry the
control is not silently treated as passing.

## Security

- The parser refuses a document type declaration, disables entity substitution,
  disables network access and enforces `stig.max_bytes` before libxml sees the
  file. XXE and entity expansion are rejected, not sanitised.
- The archived file lives on the `private` disk under `stig/ckl/<sha256>.ckl`
  or `stig/xccdf/<sha256>.xml`. It is not in the served prefix list, so it is an
  archive, not a download.
- The ingest is a shell command, not a route. There is no upload endpoint and no
  Filament action for this in the first slice.
- Finding details and comments can describe a configuration and are not copied
  into the payload or rendered.

## Limits

- `.ckl` and XCCDF only. Nessus ACAS patch scans use their own ingest; see
  `docs/integrations/nessus-patch.md`.
- A SCAP scan covers a subset of a benchmark. The payload records coverage and
  the checks the scan did not touch stay `Unknown`; the scan is not a full
  checklist.
- An XCCDF title that does not match a reviewed benchmark or alias is stored but
  marked unreviewed, and no rules apply until `config/stig.php` lists it.
- The CCI map is partial. Coverage will look low until it is extended.
- A rule for a control that a benchmark does not carry reports `Unknown`, not a
  pass. That is deliberate; it is not a finding.
- The CCI map is keyed to base controls. A control enhancement is not separately
  evidenced, and a rule is generated per base control only.
- A checklist does not reliably record whether a status came from a scan or a
  person. `--origin=manual|scan` records what the operator says; an unattributed
  checklist is attestation-level evidence, not a machine measurement.
- STIG Viewer v3 combined checklists (synthetic fixture
  `ws2022-combined.ckl`) and Evaluate-STIG element ordering (synthetic fixture
  `ws2022-evaluate-stig.ckl`) are covered by parser tests. Replace the synthetic
  fixtures with real exports when they are available before claiming production
  support for those layouts.

## First benchmark

The committed fixtures are synthetic. The parser was also dry-run on public real
exports on 25 December 2026; the files were not committed because they are
third-party artefacts and none is needed as a shipped fixture:

| Public export | Revision | Result |
|---|---|---|
| `noah12345678900/CyberAssessor` `demo/stigs/Windows_Server_2022_STIG_Sample.ckl` | `15cf29a` | Windows Server 2022 alias matched a reviewed benchmark; 4 checks, 3 linked, 1 unlinked CCI |
| `0xSteph/stig-apply-gate` `fixtures/lab/scans/ad01_2026-08-20.ckl` | `2f26768` | Windows Server 2022; 1 check, 1 linked |
| `SoteriaSoftwareLLC/openrmfpro-automation` Evaluate-STIG IIS 10.0 Server V2R10 | `0dfa6b1` | 45 checks, 22 controls linked, 45 checks linked, 1 unmapped CCI; benchmark unreviewed until listed in `config/stig.php` |
| `hens0n/eval-stig-answerfile-generator` `test-files/windows-server-2022.ckl` | `a13b47b` | 11 Windows Server 2022 checks; file carries no `CCI_REF`, so all 11 are unlinked as expected |
| `Cingulara/openrmf-web` `wwwroot/examples/apache-22-server-unix.ckl` | `d52a0c0` | Old STIG Viewer 2.8 layout; 56 checks, empty `CCI_REF` fields, 0 linked as expected |

The Windows Server 2022 sample and the Evaluate-STIG export exercise the reviewed
layout and the ordering-quirk path with real files. Before relying on the
importer for a programme's own benchmark, still run `--dry-run` against that
organisation's export and check the unlinked count and control summaries.

## Commands

```bash
# Report what would change without writing
php artisan opengrc:stig:ingest storage/app/private/inbox/ws2022-01.ckl --dry-run

# Write evidence and archive the file
php artisan opengrc:stig:ingest storage/app/private/inbox/ws2022-01.ckl --origin=manual

# Machine-readable result
php artisan opengrc:stig:ingest storage/app/private/inbox/ws2022-01.ckl --json

# A scan: the format is detected from .xml, one record per target
php artisan opengrc:stig:ingest storage/app/private/inbox/ws2022-scan.xml --origin=scan

# Force the parser when the extension is ambiguous
php artisan opengrc:stig:ingest inbox/export.dat --format=xccdf

# Generate the benchmark-scoped rules once the NIST standard is imported
php artisan opengrc:stig:rules:import ws2022

# Then evaluate as usual
php artisan opengrc:evidence:validate
```

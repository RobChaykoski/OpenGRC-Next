# Nessus patch scan evidence

OpenGRC reads a Tenable Nessus `.nessus` export (including an ACAS credentialed
patch scan) and turns it into per-host patch evidence. It does not replace the
scanner, and it does not store plugin descriptions, output or remediation text.

## Flow

1. Export a `.nessus` file from a credentialed patch scan.
2. `php artisan opengrc:nessus:ingest <path>` writes one evidence record per host.
3. `php artisan opengrc:nessus:rules:import` creates the patch-threshold rule on
   `SI-2`.
4. A host with a critical or high finding fails the rule and opens a finding.
5. The original file is kept in private storage by content hash.

## What the parser reads

| Element | Used for |
|---|---|
| `Report@name` | Scan identity in the payload. |
| `ReportHost@name`, `host-fqdn`, `host-ip` | Asset identity. A host with no name is skipped and counted. |
| `host-ip`, `operating-system` | Recorded on a proposed asset. |
| `HOST_END`, `HOST_START` | Capture time, when parseable; otherwise the file's modification time. |
| `ReportItem@severity` (0–4) | Severity count. A missing attribute falls back to `risk_factor`. |
| `ReportItem@pluginID` | Plugin identifiers at medium, high and critical, capped at 200 each. |

Plugin names, synopsis, description, solution and plugin output are **not**
stored. They stay in the archived file.

## Scheduled directory ingest

A scanner host copies `.nessus` exports into the private drop folder and the
scheduler ingests them, or run the command yourself:

```bash
php artisan opengrc:nessus:ingest:dir --dry-run
php artisan opengrc:nessus:ingest:dir
php artisan opengrc:nessus:ingest:dir --path=/srv/drop --limit=50 --json
```

Defaults in `config/patch.php`:

| Path | Default |
|---|---|
| Incoming | `storage/app/nessus/incoming` (`NESSUS_INCOMING_PATH`) |
| Processed | `storage/app/nessus/processed` (`NESSUS_PROCESSED_PATH`) |
| Failed | `storage/app/nessus/failed` (`NESSUS_FAILED_PATH`) |

Behaviour:

- Only regular `*.nessus` files are read. A symlink is skipped, and a file over
  the 100 MB cap is rejected without being parsed.
- A successful file moves to `processed`; a bad file moves to `failed` with a
  `.error.txt` sidecar. The command exits non-zero if any file failed.
- A lock stops two runs from processing the same file. A missing incoming
  directory is a no-op, so the schedule can ship before the first scan.
- `--dry-run` reads and validates but does not write or move.
- There is no push endpoint. The transport stays the operator's (a mounted
  folder, `scp`, or a scanner-host timer).

The scheduler runs it every 15 minutes in `app/Console/Kernel.php`.

## What is stored

One record per host, with `evidence_type = nessus-patch` and an external id of
`nessus:<hostname>`. The payload holds the report name, the host identity, the
source file's SHA-256 and size, the severity counts and the plugin identifiers.

The record status is `Unknown`. Ingestion is not the verdict; a rule is.

Re-ingesting the same content is a no-op. A newer scan of the same host appends
a record and the validator reads the latest one.

## The rule

`opengrc:nessus:rules:import` creates one rule per control in
`config/patch.php` (default `SI-2`, patch remediation):

```json
{
  "match": { "evidence_type": "nessus-patch" },
  "assert": [
    { "path": "counts.critical", "op": "eq", "value": 0 },
    { "path": "counts.high", "op": "eq", "value": 0 }
  ]
}
```

A control that has not been imported is skipped and reported. The import is
idempotent and versioned like the STIG rules.

## Security

- The same XML boundary as the STIG parsers: no DTD, no entity substitution, no
  network access, and a 100 MB cap before libxml sees the file.
- The archive lives on the `private` disk under `patch/nessus/<sha256>.nessus`
  and is not in the served prefix list.
- The ingest is a shell command, not a route.
- Plugin output can contain host configuration and is not copied into the
  payload or rendered.

## Limits

- Patch evidence, not vulnerability management. The rule is a severity
  threshold; it does not track a specific CVE, patch or remediation ticket.
- A host with no `ReportHost` name is skipped and counted, not guessed from an
  address.
- Only the controls in `config/patch.php` get a rule. `RA-5` is a reasonable
  second control once the programme decides how it wants to treat informational
  and medium findings.
- The record proves what the scan reported at capture time, not that the patch
  is still missing today.

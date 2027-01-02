# Reference datasets

Reference datasets are pinned, read-only source files shipped with OpenGRC for
research and vendor discovery. They are **not frameworks**, control libraries,
rankings, endorsements, vendor assessments or compliance evidence, and the
command that reads them never writes to the OpenGRC database.

The provenance register is `config/reference_datasets.php`. Each entry records
the publisher, snapshot version and dates, licence, source URLs, citation,
file paths, SHA-256 hashes and expected record counts.

## Agent Index

Registered code: `agent-index`

**Agent Index: AI Agents for Compliance, Security & Risk + Verified Audit Firms**
by Heritage Services (`https://theagentindex.io/data/`), retrieved from
`https://huggingface.co/datasets/theagentindex/agent-index-grc-ai-agents-and-auditors`
on 2027-01-02.

| Item | Value |
|---|---|
| Snapshot | `agents.json` 0.1.24, `auditors.json` 0.1.26 |
| Generated | 2026-10-23 |
| Agent records | 407 |
| Audit firm records | 503 |
| Categories / frameworks / regions | 6 / 10 / 7 |
| Licence | CC BY 4.0 (Creative Commons Attribution 4.0 International) |
| Citation | Agent Index by Heritage Services (https://theagentindex.io). Dataset version 0.1.24/0.1.26. |

Pinned files live under `resources/data/reference/agent-index/`:

| File | SHA-256 |
|---|---|
| `agents.json` | `5493a0c7f1902b06956fa996c33cd9222c7396b9c094a0bad056725716f9265a` |
| `auditors.json` | `073764742a76325b9f552708f4fcbb6348e4f16edd982b663dd509c03b75ec6a` |
| `README.md` | `6a6e2069c61e2d964998773fa39ee1e44384a68d11b87b17f5e5635fee28dc5b` |
| `LICENSE.txt` | `9ba9550ad48438d0836ddab3da480b3b69ffa0aac7b7878b5a0039e7ab429411` |

`NOTICE.txt` is a local addition recording attribution, snapshot dates and the
boundary rules. The four upstream files are kept unmodified.

## Using the command

```bash
# List registered datasets
php artisan opengrc:reference-dataset --list

# Summary, validation, or API-style JSON
php artisan opengrc:reference-dataset agent-index
php artisan opengrc:reference-dataset agent-index --validate
php artisan opengrc:reference-dataset agent-index --json
php artisan opengrc:reference-dataset agent-index --validate --json

# Search agents (filters are case-insensitive; --framework matches slugs or names)
php artisan opengrc:reference-dataset agent-index --type=agents \
  --category=compliance --framework=soc2 --query="evidence" --limit=10

# Search audit firms
php artisan opengrc:reference-dataset agent-index --type=auditors \
  --framework="ISO 27001" --country=Canada --limit=10

# Full JSON export of matches (limit 0 returns every match)
php artisan opengrc:reference-dataset agent-index --type=agents --category=security --limit=0 --json
```

Available agent filters: `--query`, `--category`, `--framework`, `--country`,
`--task`, `--limit`. Auditor filters: `--query`, `--framework`, `--country`,
`--limit`. `--category` and `--task` apply only to agents.

## Boundaries and privacy

- **No database import.** There is no model, migration or table for these
  datasets. Search output is for discovery; any decision to pursue an agent or
  audit firm belongs in an `Application`/`Vendor` record with the normal risk
  assessment, due diligence and evidence process.
- **Not an assessment.** Inclusion in the dataset is not a statement about
  security, quality, suitability or independence. Vendor claims (frameworks,
  accreditations, pricing, integrations) are upstream assertions; check the
  record's `source_url`/`sources` and `last_checked` date against the primary
  source before relying on them.
- **Firm-level public data only.** Records are public company/agent listings.
  Do not add private contacts, personal data or local assessment conclusions to
  the reference files. Upstream metadata contains a maintainer contact address
  and a government program address; keep the files verbatim and do not copy
  those addresses into vendor records.
- **Attribution.** CC BY 4.0 requires attribution with any redistribution or
  derivative use. Keep `NOTICE.txt`, `LICENSE.txt` and the citation with the
  files; review the upstream terms before republishing.

## Updating a snapshot

1. Download the new upstream files to a temporary directory outside the repo.
2. Review the upstream `README.md`, `meta` version/licence/date fields and
   licence terms.
3. Replace the files under `resources/data/reference/agent-index/`, update
   `NOTICE.txt`, and update hashes, versions, dates and expected counts in
   `config/reference_datasets.php`.
4. Run `php artisan opengrc:reference-dataset agent-index --validate` and the
   `ReferenceDatasetCommandTest` suite. A deliberate snapshot change is the
   only reason to update the hashes in config.

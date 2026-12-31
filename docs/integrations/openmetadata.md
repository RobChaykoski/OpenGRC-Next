# OpenMetadata catalog evidence

OpenMetadata is a data catalog: it owns schemas, tables, columns, owners, tags,
domains, lineage and data-quality results. OpenGRC reads a bounded, metadata-only
slice and turns it into **catalog governance evidence** for DSPM and data
governance controls. See ADR 0020 for the decision and the boundary.

This is a **read-only** integration. OpenGRC never writes tags, owners or
glossary terms back to the catalog, and it never reads sample data, profiler
values, table rows or query text.

## Boundary

| OpenGRC owns | OpenMetadata owns |
|---|---|
| Controls, evidence requests, risk, audit and review state | The catalog: data assets, owners, tags, domains, lineage, quality tests |
| Catalog coverage evidence per service | The authoritative metadata and its ingestion |
| The OpenGRC data-classification vocabulary | The catalog's tag and classification vocabulary |
| Control links and evidence history | Metadata freshness and catalog curation |

The two classification vocabularies are **mapped**, not merged. A catalog tag is
counted even when OpenGRC has no code for it; it is never silently guessed.

## What is collected

One evidence record per catalog service (`databaseService`) with:

| Field | Meaning |
|---|---|
| `tableCount` | Tables read in the run |
| `columnCount` | Columns across those tables |
| `ownedTableCount` | Tables with at least one owner |
| `classifiedTableCount` | Tables with a classification tag on the table or any column |
| `unownedTableCount`, `unclassifiedTableCount` | The gaps |
| `ownerCoveragePercent`, `classificationCoveragePercent` | Coverage, rounded to one decimal |
| `classificationTags` | Counts by tag FQN, top 20 |
| `mappedClassifications` | Counts by OpenGRC data-classification code |
| `classificationNamespaces` | The namespaces this run treated as classifications |
| `capturedAt` | UTC collection time |

The evidence type is `catalog-governance`. The external id is
`openmetadata:catalog:<service>`, so a re-run updates the same measurement
identity for the same collection time.

### Per-database SQL compliance evidence

The same table read also emits one `catalog-database` record per discovered
database from the table's `database` and `databaseSchema` references:

- external id `openmetadata:database:<service>.<database>`;
- database-level table, column, schema, ownership and classification counts;
- `sensitiveTableCount` separate from total classified tables: `PII.None`
  maps to the explicit `non_sensitive` classification with sensitivity 2 and is
  not counted as a sensitive table;
- bounded catalog owner names (up to five per database) for owner suggestion;
- classification tags and mapped OpenGRC classifications;
- no table names, column values, sample rows or database credentials.

This is the data source for **Exposure -> SQL compliance** (`/app/sql-compliance`).
The page is a compliance review workflow, not a database manager:

- reviewers see each discovered database, catalog coverage and a suggested
  classification/sensitivity derived from `config/openmetadata.php`
  `suggestion_rules` and `tag_map`;
- accepting a suggestion creates or links a `DataAsset` in the compliance
  register with the suggested classification, sensitivity and data types;
  regulatory regimes, ownership, business criticality and record count are
  deliberately left unknown for the reviewer to complete;
- dismissing records why the database stays out of the register;
- every decision is stored in `data_catalog_reviews` with reviewer, timestamp
  and a metadata-only suggestion snapshot;
- catalog owner names are shown and an unambiguous exact match to an OpenGRC
  user (name, email or email local part) is suggested and assigned on
  acceptance; unmatched owners remain for the reviewer;
- if new catalog evidence arrives after a decision, the row flags
  **Catalog updated after review** rather than silently overwriting the
  reviewer's choice;
- viewers can read the page, export the review CSV and see suggestions but
  cannot accept or dismiss;
- admins with confirmed MFA can run **Run OpenMetadata collection** from the page
  header; the action uses the command-centre policy, throttle and audit log;
- pending, stale and changed SQL reviews appear in the command-centre catalog
  card and action queue, and the Data posture page includes SQL review status
  and sensitive-table counts.

The **Data assets** register adds a scope column (`OpenMetadata table`,
`SQL compliance database`, `Manual register`), scope/owner/classification/
missing-governance filters, CSV export, and bulk actions to assign an owner,
classification, criticality, exposure and regulatory regimes.

### Data governance report

**Exposure -> Data governance report** (`/app/data-governance-report`) is a
read-only report page with a **Download PDF** action. It combines:

- OpenMetadata catalog governance by service, classification tags and mapped
  OpenGRC classifications;
- SQL compliance review status, suggestions, sensitive tables and reviewers;
- data asset register completeness by scope (owner, classification, criticality,
  regimes);
- catalog trend snapshots derived from append-only governance evidence;
- generated and source-snapshot timestamps.

The report contains aggregate metadata only: no SQL credentials, table names,
column values, sample rows, DLP matched values, hashes or reviewer notes. The
same boundary applies to its PDF output.

OpenGRC never accepts SQL credentials and never connects to, queries or manages
the database. If no per-database evidence exists yet, the page falls back to the
latest `catalog-inventory` database list with coverage unknown until the next
collection.

The latest consolidated inventory also carries data-quality test case counts
from `/v1/dataQuality/testCases`: total, success/failed/aborted/queued, pass
rate and dimension counts. Only metadata is stored; row-level results and values
are never requested. The command centre catalog card and the data governance
report show this quality summary.

The **Data posture** page shows the latest aggregate per service as ownership
and classification coverage cards, plus the age of the oldest collection. It
also reads the latest consolidated `catalog-inventory` record for database,
schema, table and column counts and for catalog freshness, so it agrees with the
command centre and Estate pages when only inventory evidence has arrived. It
reads evidence, not the live API, so the numbers stay honest when collection
stops.

### Status mapping

| Situation | Status |
|---|---|
| Every table has an owner and a classification | `effective` |
| At least one table has no owner or no classification | `failed` |
| The catalog has no tables | `unknown` with `reason: no_tables` |
| The API is unreachable, rejects the token, truncates pagination or disagrees with its own total | Collection fails; no record is written |

A `failed` status is a governance finding, not an integration error. The control
is "the data inventory is owned and classified"; the payload proves which part is
missing. Validation rules can map the same evidence to other frameworks or
require a higher threshold.

In **Admin → Evidence sources**, create a source of type **OpenMetadata**:

Catalog metadata is scoped: system schemas (`information_schema`, `pg_catalog`,
`pg_toast`, `mysql`, `performance_schema`, `sys`, SQLite internals) are excluded
from governance coverage, database compliance counts and the data-asset mirror.
The table request asks only for `columns,tags,owners,service`; `domains` is not
requested because it has no consumer. The inventory evidence stores only the
service and database name lists plus counts and data-quality aggregate; other
inventory types are counted but their names are not persisted.

Classification tags from the `PII` and `SWOCTS` namespaces are mapped through
`config/openmetadata.php`. Catalog labels mirrored into `data_assets` start as
`suggested`; a reviewer confirms them (status `confirmed`, reviewer and time
recorded). A confirmed classification is never overwritten by a later catalog
sync. OpenMetadata automated/baseline tags are therefore proposals until
reviewed.

## Configure the source

| Field | Value |
|---|---|
| API base URL | `https://openmetadata.example/api` (the `/v1` suffix is optional) |
| Bot token | A read-only OpenMetadata bot JWT |
| CA bundle | Optional PEM path on the OpenGRC host; TLS verification is never disabled |
| Timeout | Seconds, 1–120 |
| Primary control | Optional; a direct control link for display |

The token is stored in the encrypted `configuration` attribute. It is never sent
back to the browser, never written to logs, and a blank field on edit keeps the
stored token. Rotate it by issuing a new bot token, saving it, then revoking the
old one.

### Create a read-only bot token

1. In OpenMetadata, go to **Settings → Bots** as an administrator.
2. Create a bot for OpenGRC (do not reuse the ingestion bot) and give it a
   read-only role on the metadata it needs.
3. Copy the JWT once and store it as a secret in your deployment.
4. Record the owner and a rotation date.

## Global settings

These apply to every OpenMetadata source and live in `.env` or
`config/openmetadata.php`:

```dotenv
# Comma-separated classification root names. A table is classified when it or a
# column carries a tag in one of these namespaces.
OPENMETADATA_CLASSIFICATIONS=PII

# Bound one run. Raise the cap before enabling a very large catalog.
OPENMETADATA_PAGE_SIZE=100
OPENMETADATA_MAX_PAGES=50

# Metadata-only services to keep out of data-asset, SQL-compliance and catalog
# governance counts. Example: the synthetic OpenCyberRange curriculum bundle.
OPENMETADATA_EXCLUDED_SERVICES=OpenCyberRange
```

The tag map is curated in `config/openmetadata.php`:

```php
'tag_map' => [
    'PII.Sensitive' => 'personal_information',
    'PII.NonSensitive' => 'personal_information',
],
```

Add a mapping only after agreeing the target OpenGRC classification code. An
unknown tag is still counted in `classificationTags`; it is simply absent from
`mappedClassifications`.

## Run a collection

```bash
# Read the catalog and report counts without writing evidence
php artisan opengrc:evidence:collect --source=<id> --dry-run

# Write the measurements
php artisan opengrc:evidence:collect --source=<id>

# Keep it fresh
*/60 * * * * cd /var/www/opengrc && php artisan opengrc:evidence:collect --source=<id> >> storage/logs/evidence.log 2>&1
```

A catalog changes more slowly than an endpoint. Hourly or daily is usually
enough; the evidence browser and `opengrc:doctor` show the age of the last
measurement.

## Mirror catalog tables into the data-asset register

`opengrc:openmetadata:sync` reads the same configured source and bot token as the
evidence connector and projects table-level metadata into the OpenGRC register.
It remains one-way: OpenGRC never writes tags, owners or glossary terms back to
the catalog and never requests sample data, profiler values, table rows or
credentials.

Each run:

- upserts one `DataAsset` per catalog table with a stable `OM-<slug>-<hash>` code;
- matches OpenMetadata table owners to OpenGRC users by name, email or email
  local part (for example `rob` -> `rob@swocts.com`);
- maps PII classification tags through `openmetadata.tag_map` to a
  `DataClassification`; `PII.Sensitive` maps to sensitivity 4 and
  `PII.NonSensitive` to sensitivity 3, and mapped classifications populate
  `data_types` (for example `personal_information` -> `pii`);
- stores the OpenMetadata table description when present;
- upserts one discovered Application per database service (`source=openmetadata`,
  external key `openmetadata:service:<fqn>`), links it to a matching hosting
  Asset by service host IP/hostname or service-name fallback, and links every
  table asset to that application;
- preserves human-maintained fields (`record_count`, `exposure`, business
  criticality, jurisdictions, regulatory regimes, vendors, risks and
  implementations); a table that disappears from a complete crawl is deactivated
  rather than deleted;
- writes inside one transaction and fails before writing if pagination is
  truncated, a total mismatches or a request fails.

```bash
docker compose exec -T app php artisan opengrc:openmetadata:sync --dry-run
docker compose exec -T app php artisan opengrc:openmetadata:sync
```

The scheduled task runs daily at **04:15 UTC**, after OpenMetadata's 03:00 UTC
catalog ingestion and backup window.

## API contract

The connector reads:

```http
GET /v1/tables?fields=columns,tags,owners,service&limit=100&after=<cursor>
Authorization: Bearer <bot-token>
Accept: application/json
```

It follows the `paging.after` cursor to the end. A run that reaches
`OPENMETADATA_MAX_PAGES`, or reads fewer rows than `paging.total`, fails rather
than storing a smaller estate. Unknown fields are ignored so a catalog upgrade
does not need an OpenGRC release.

The connector does **not** call `/v1/classifications`; classification namespaces
are configuration, which keeps the evidence deterministic and avoids depending on
a second permission.

## Failure handling

| Status | Meaning | Action |
|---|---|---|
| `200` | Data returned | Aggregate and store evidence |
| `401` | Token missing, expired or wrong | Fail; issue a new bot token |
| `403` | Bot lacks read access to tables or fields | Fix the bot role; do not widen the token to an admin |
| `429` | Rate limited | Retry later; reduce the page size or frequency |
| `5xx` / network | Catalog unavailable | Fail; keep the previous evidence and treat it as stale |
| Truncated / total mismatch | The run did not read the whole estate | Raise the page cap or fix the API; do not accept partial coverage |

## Security and privacy

- The bot token is a bearer secret with broad read access. Store it as a secret,
  scope the bot, and rotate it. Never paste it into a ticket or screenshot.
- TLS only in production. A private CA is supported through the CA bundle; the
  connector never disables certificate verification.
- Request metadata only. Do not add `sampleData`, `tableProfile` or
  `columnProfile` to the `fields` list; profiling output can contain personal data.
- Catalog metadata (table names, column names, descriptions, tags) can itself be
  personal or confidential. Keep the evidence browser and exports scoped like any
  other evidence.
- Aggregate evidence stores counts and tag counts; the separate table-level
  register mirror stores table FQNs only in `data_assets` after the privacy
  review recorded for that feature. Neither path stores column values, sample
  rows, profiler output or query text.
- The OpenMetadata quickstart compose (Elasticsearch, MySQL/PostgreSQL, server,
  ingestion/Airflow) is an evaluation stack. It requires at least 6 GiB RAM and
  4 vCPUs and ships default admin credentials. Do not expose it, and do not add it
  to OpenGRC's default compose. Use SSO, TLS, changed credentials and a separate
  deployment for anything real.

## Limits

Phase 1 does not:

- mirror columns or the lineage graph into OpenGRC (the separate register sync
  above projects table-level data assets only);
- collect data contracts or row-level data-quality results (test-case status aggregates are collected);
- write tags, owners or glossary terms back to the catalog;
- support more than one catalog per source or an implicit multi-tenant merge;
- replace OpenDiscoveryEngine or OpenDLP. The catalog says where data is and who
  owns it; the scanner says what is in it; DLP says what may move.

When a catalog gap is accepted, record the exception in OpenGRC and link it to
the control. Do not silence it by removing the classification namespace.

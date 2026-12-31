# OpenMetadata deployment

OpenMetadata is deployed as a standalone catalog service on a dedicated VM on
`pve3`, separate from OpenGRC and OpenCyberRange. That keeps the catalog,
Elasticsearch and Airflow footprint, data and backups isolated from the GRC
console; OpenGRC reads it only through the read-only connector described in
[../integrations/openmetadata.md](../integrations/openmetadata.md) and ADR 0020.

## Placement

| Item | Value |
|---|---|
| Proxmox node | `pve3` (`172.16.16.98`) |
| VM | `1091`, name `OpenMetadata` |
| Resources | 8 vCPU, 24 GiB RAM, 100 GiB disk, `FasterContainers` |
| Address | `172.16.16.89/24`, gateway `172.16.16.16` |
| Internal DNS | `openmetadata.swocts.com → 172.16.16.89` on TechDNS1/2 (`172.16.16.36`, `172.16.16.46`) |
| OS | Ubuntu 24.04 cloud image, Docker 29, Compose v5 |
| Version | OpenMetadata 2.1.2 (`docker.getcollate.io/openmetadata/server:2.1.2`) |
| Console/API | `https://openmetadata.swocts.com/` and `https://openmetadata.swocts.com/api` |
| TLS | Let's Encrypt certificate via Cloudflare DNS-01, renewed by `certbot.timer` |
| Access | UFW allows 22/80/443 only from `172.16.16.0/24`; no public DNS A record |

The service is internal-only. Ports `8585` (server), `8586` (admin/health),
`8080` (Airflow API), `5432` and `9200` are bound to `127.0.0.1` or only on the
Docker network; only Nginx on 80/443 is published. `opengrc-prod` reaches the
API at `https://openmetadata.swocts.com/api` using normal system CA trust.

`FasterContainers` was 92% after allocating the VM disk, then dropped to
64.53% on 28 Dec 2026 after removing Nextcloud's stale unused 200 GiB disk and
moving PatchMon and NGXPM to `SlowContainers`. Monitor storage before adding
substantial catalog volume.

## Stack and hardening

The stack lives in `/opt/openmetadata/docker-compose.yml` and runs:

- `openmetadata-postgresql` (`openmetadata/postgresql:2.1.2`), initialised from
  `/opt/openmetadata/init/postgres-script.sql` with generated credentials for
  `openmetadata_db` and `airflow_db` (upstream image defaults are not used);
- Elasticsearch 9.3.0 with X-Pack security enabled and a generated password;
- the OpenMetadata server and migration job, plus the Airflow 3 ingestion
  service;
- Nginx on the VM terminating public ACME TLS with the Let's Encrypt
  certificate at `/etc/letsencrypt/live/openmetadata.swocts.com/`. The old
  private CA remains at `/opt/openmetadata/certs/` and its Nginx config backup
  is `/etc/nginx/sites-available/openmetadata.bak-private-ca-20261228`.

Hardening applied on first boot:

- the initial basic `admin` password for `admin@swocts.com` was rotated, then
  basic authentication was replaced with Authentik OIDC; the old local password
  is retained only in `/opt/openmetadata/secrets/admin-password.txt` for the
  rollback path;
- self-signup is disabled, and admin access is limited to `admin@swocts.com`
  and `rob@swocts.com` with sign-in domains restricted to `swocts.com`;
- JWT signing uses a generated RSA key pair
  (`/opt/openmetadata/secrets/private_key.der` and `public_key.der`), not the
  image defaults;
- the database, Elasticsearch, Airflow and Fernet secrets are generated in
  `/opt/openmetadata/.env` (mode 600, root-only);
- session cookies are forced secure and HSTS is enabled at the application.

The bot token, Authentik client secret and service secrets must not be posted
in tickets or chat. Read them from the owning host when needed:

```bash
ssh openmetadata
sudo cat /opt/openmetadata/secrets/opengrc-bot-token.txt
# OIDC client credentials are in /opt/openmetadata/.env and on ocr-prod at
# /home/rchaykoski/authentik/openmetadata-oidc-client.json (mode 600).
```

## Authentik OIDC

OpenMetadata uses Authentik as its only interactive login:

- Authentik provider **OpenMetadata** (`pk=12`, confidential client, authorization
  code + refresh token) and application **openmetadata**;
- redirect URI: `https://openmetadata.swocts.com/callback`;
- discovery: `https://auth.swocts.com/application/o/openmetadata/.well-known/openid-configuration`;
- application policy binding to group `swocts-platform-admins`, matching
  GoPhish; a user outside the group cannot complete sign-in;
- a provider-specific `email` scope mapping named **OpenMetadata email
  verified** supplies `email_verified: true`; default Authentik mappings emit
  `false`, which OpenMetadata rejects for administrator-managed accounts;
- server env: `AUTHENTICATION_PROVIDER=custom-oidc`,
  `AUTHENTICATION_*`/`OIDC_*` pointing at Authentik, `SECURITY_CONFIG_SOURCE=ENV`
  so compose is authoritative, and `AUTHENTICATION_PUBLIC_KEYS` containing
  Authentik's JWKS plus the server's own JWKS for bot tokens.

`rob@swocts.com` was pre-created as an OpenMetadata admin and `admin@swocts.com`
already existed, so existing-account OIDC matching works with self-signup off.
The OIDC flow was verified headlessly with Edge: `Sign in with Authentik` →
Authentik username/password → consent → OpenMetadata home as
`authentik Default Admin` (`admin@swocts.com`). The `swocts` Authentik user has
TOTP enrolled and was not used for an automated login.

Authentik backup before this change:
`/home/rchaykoski/authentik/authentik-db-before-openmetadata-oidc-20261228.sql`.
Its admin password and OIDC client record are root/owner-only on the respective
hosts.

### Break-glass rollback to basic auth

Assets saved on the OpenMetadata VM before the OIDC switch:

- `/opt/openmetadata/docker-compose.yml.bak-basic-auth-20261228`
- `/opt/openmetadata/.env.bak-basic-auth-20261228`
- `/opt/openmetadata/backups/openmetadata-db-before-oidc-20261228.sql.gz`

To recover access if Authentik is unavailable:

```bash
cd /opt/openmetadata
sudo cp docker-compose.yml.bak-basic-auth-20261228 docker-compose.yml
sudo cp .env.bak-basic-auth-20261228 .env
sudo docker compose run --rm openmetadata-server ./bootstrap/openmetadata-ops.sh remove-security-config --force
sudo docker compose up -d --force-recreate openmetadata-server
```

Then sign in with `admin@swocts.com` and the password in
`/opt/openmetadata/secrets/admin-password.txt`. Re-apply the OIDC compose/env
changes and restart the server after Authentik is healthy again.

## Internal DNS and certificate

Both internal Technitium servers (TechDNS1 `172.16.16.36` and TechDNS2
`172.16.16.46`) answer the authoritative `swocts.com` zone. The
`openmetadata.swocts.com` A record points to `172.16.16.89` on both. The
Technitium admin credentials were reset during this change and the resulting
password is in `/root/techdns-admin-password.txt` on `pve3` (mode 600); the
previous auth files are kept as `auth.config.bak-20261228` in each container's
config volume.

The VM's Nginx certificate is issued by Let's Encrypt using the Cloudflare
DNS-01 challenge. The Cloudflare API token lives in OpenBao
`secret/opengrc/cloudflare-dns`; certbot's `systemd` unit runs
`/usr/local/sbin/swocts-cloudflare-token-sync` before renewal to write the
short-lived `/run/swocts/cloudflare.ini` (mode 600) from a read-only OpenBao
token at `/etc/swocts/openbao-certbot-token`. No static Cloudflare token file
remains under `/etc/letsencrypt`. Certbot's system timer renews the
certificate and `/etc/letsencrypt/renewal-hooks/deploy/reload-nginx.sh`
reloads Nginx. See [cloudflare-dns/](cloudflare-dns/README.md) for the token
workflow and rotation steps. The renewal dry run succeeded on 29 Dec 2026.
No public DNS record is required.

Two other certificates on the same VM, `swocts-internal-20261228` and
`immich.swocts.com`, are also uploaded to NPM as certificate ids 117 and 119.
`/etc/letsencrypt/renewal-hooks/deploy/npm-cert-sync.py` (reference copy and
runbook in [npm-cert-sync/](npm-cert-sync/README.md)) uploads renewed PEM files
to those NPM certificates and triggers NPM's nginx reload. Its NPM automation
credentials are in `/etc/letsencrypt/npm-sync.json` (root, mode 600), copied
from OpenBao `secret/opengrc/npm-automation`.

## OpenGRC source

OpenGRC has evidence source **7, `OpenMetadata (production)`**, with:

| Field | Value |
|---|---|
| API base URL | `https://openmetadata.swocts.com/api` |
| Bot | `OpenGRCReader` / `opengrcreader` (`opengrc-reader@swocts.com`) |
| Token | 90-day JWT, stored encrypted by OpenGRC and also at `/opt/openmetadata/secrets/opengrc-bot-token.txt` on the VM; expires around 2027-03-28 |
| CA bundle | None; the API uses a publicly trusted Let's Encrypt certificate |
| Timeout | 20 seconds |

OpenGRC currently receives three `catalog-governance` services:

| Service | Tables | Columns | Owner | Classification | Status |
|---|---:|---:|---:|---:|---|
| `OpenMetadata Catalog PostgreSQL` | 301 | 2,838 | 100% | 100% | Effective |
| `OpenCyberRange Lab PostgreSQL` | 203 | 2,207 | 100% | 100% | Effective |
| `parallax` | 123 | 1,542 | 100% | 100% | Effective |

On 28 December 2026 the OpenGRCReader bot applied an initial metadata-only
governance baseline in OpenMetadata: `rob@swocts.com` owns every table, service,
database and schema, and each table has a `PII` classification tag. The tag is
derived from column metadata: direct identifier/credential columns are
`PII.Sensitive` (28 tables), indirect identifiers are `PII.NonSensitive` (91
tables), and tables with neither are `PII.None` (508 tables). The collection
after this baseline shows 100% owner and classification coverage and the catalog
governance evidence moved to Effective. This is an initial baseline for
data-owner review, not a substitute for reviewing the classification with the
business; the tag descriptions record that caveat.

### Catalog ingestion

- The self-catalog workflow is
  `/opt/openmetadata/ingestion-workflows/openmetadata-postgres.yaml` (mode 600;
  it contains the bot token and OpenMetadata DB password). Keep it root-only.
- The `OpenGRCReader` bot user was granted `IngestionBotRole` so it can create
  and update services and assets.
- A daily cron runs the self-catalog ingestion at 03:00 UTC:
  `/etc/cron.d/openmetadata-ingestion` logs to
  `/var/log/openmetadata-ingestion.log`. The initial run processed 384 records
  (380 assets) with 0 errors.
- **OpenCyberRange labdb** was cataloged through the existing read-only
  `openmetadata_reader` role (`default_transaction_read_only = on`; CONNECT and
  USAGE on `public`, SELECT on the 134 public tables/views). The password is in
  `/home/rchaykoski/openmetadata-ocr-db-password.txt` (mode 600) on `ocr-prod`.
  Because `ocr-pg-gateway` intentionally allows only `172.16.16.44/32`, the
  ingestion workflow was run once from `ocr-dev` (the allowed host) against
  `172.16.16.41:5432`; it processed 509 records with 0 errors. The workflow
  uses a read-only login and fetches metadata only.
- The OCR labdb workflow is scheduled weekly on Sunday at 03:20 UTC from
  `ocr-dev` (`/home/ocrv2/bin/ingest-ocr-labdb.sh`, log
  `/home/ocrv2/ocr-labdb-ingest.log`). Its workflow file
  `/home/ocrv2/.config/ocr-labdb/metadata-ingest.yaml` is owner-only (mode 600)
  and holds the OpenMetadata bot JWT and the read-only database password
  sourced from `/home/rchaykoski/openmetadata-ocr-db-password.txt` on
  `ocr-prod`. It reuses the existing `ocr-dev` gateway allowlist; no allowlist
  widening is needed. Reference copies and the run/rotation steps are in
  [openmetadata-labdb/](openmetadata-labdb/README.md). On 30 December 2026 the
  manual run processed 508 records with 0 errors and 100% success. For additional
  business databases, create a similarly scoped read-only role and workflow
  after owner approval.

The Homepage operations dashboard now includes **OpenMetadata** and **OpenBao**
cards. The `lab-status` sidecar exposes `GET /api/openmetadata`, which reads the
OpenMetadata API with the read-only bot token (injected as
`HOMEPAGE_VAR_OPENMETADATA_TOKEN`; the same env bundle is mirrored to OpenBao
`secret/opengrc/homepage-credentials`) and returns service, table, column,
owner-coverage and classification-coverage counts for the Homepage widget.
The token is read-only and never rendered in the dashboard.

Run a collection from the OpenGRC host:

```bash
cd ~/opengrc
docker compose exec -T -e HOME=/tmp app php artisan opengrc:evidence:collect --source=7 --dry-run
docker compose exec -T -e HOME=/tmp app php artisan opengrc:evidence:collect --source=7
```

The old private CA copy
`/var/www/html/storage/app/private/certs/openmetadata-ca.pem` may be removed
from the OpenGRC storage volume once no rollback to the private-CA deployment is
needed.

### OpenCyberRange metadata bundle

OpenCyberRange exports a publication-safe bundle for OpenMetadata at
`OpenCyberRange/opencyberrange-next/docs/_project_overview/openmetadata/`
(release 5.65.103, 312 labs, 20 tracks, 768 source glossary terms, 128
data-dictionary tables / 587 columns). The loader and runbook are in
[openmetadata-ocr-metadata/](openmetadata-ocr-metadata/README.md).

When loaded, OpenMetadata has service `OpenCyberRange` (CustomDatabase),
databases `curriculum` and `platform`, the track schemas and lab tables, the
data-dictionary schema, the `OpenCyberRangeGlossary`, six classifications and
table/column custom properties. Set
`OPENMETADATA_EXCLUDED_SERVICES=OpenCyberRange` on OpenGRC so the synthetic
training service is not mirrored into data assets, SQL compliance or catalog
governance evidence.

### Classification

- The custom classification `SWOCTS` has 12 tags (`Credentials`, `Financial`,
  `PaymentCard`, `Health`, `Student`, `GovernmentId`, `Contact`,
  `Infrastructure`, `AssessmentAnswerKey`, `Telemetry`, `SourceCode`,
  `NonSensitive`). The metadata-only labeler is
  `/opt/openmetadata/ingestion-workflows/swocts-labeler.py` (mode 700, root).
  It applied 32 column tags across 23 tables (19 credentials, 7 contact,
  5 infrastructure, 2 student).
- Auto classification uses the OpenMetadata 2.1.2 external workflow. The
  command is `metadata classify -c <workflow.yaml>`, **not** `metadata ingest`;
  `ingest` silently runs only the source/sink without the classifier.
- OpenMetadata 2.1.2 has an upstream schema mismatch for database
  AutoClassification workflows (`threads`, `includeTables`, mark-deleted flags).
  `/opt/openmetadata/ingestion-workflows/sitecustomize.py` supplies read-only
  defaults; run the container with `-e PYTHONPATH=/work` to load it.
- The self-catalog classification runs weekly Sunday 03:45 UTC from
  `/etc/cron.d/openmetadata-classification` (224 tables, sampled with
  `storeSampleData: false`). On 30 December 2026 the OCR `labdb` workflow ran
  from `ocr-dev` via the ingestion container with `--entrypoint metadata`
  (the workflow YAML must use `https://openmetadata.swocts.com/api`; the YAML
  is mode 600 in `/tmp/ocr-auto/` and contains the bot token, so remove/clean
  it after use). It processed 118 tables with 0 errors and applied **76 PII
  column tags** (70 non-sensitive, 6 sensitive). Automatic tags are suggestions;
  OpenGRC keeps confirmed human decisions separate.
- The agent should run the classification container as root (`-u 0:0`) when
  reading a mode-600 workflow file, and never print the YAML/token to logs.

### Register sync

`opengrc:openmetadata:sync` mirrors the catalog's table metadata into the
OpenGRC data-asset register and creates discovered Applications for the catalog
database services. The first live run on 29 December 2026 created 627 data
assets; the 30 December intake excludes system schemas (`information_schema`,
`pg_catalog`, etc.), leaving **489 active data assets** and **138 deactivated
system-schema assets**. All 489 active assets start as `suggested`; a reviewer
confirms a label in the Data Asset UI and later catalog syncs never overwrite a
confirmed label. The classification source distribution after the 30 December
OCR labdb classification is `PII.None` 335, `PII.NonSensitive` 117,
`PII.Sensitive` 32, `SWOCTS.Credentials` 4 and `SWOCTS.Student` 1. The resync
is idempotent and the schedule runs daily at 04:15 UTC; `opengrc:openmetadata:sync`
now resolves its OpenBao secrets token at runtime instead of using a stale
container env.

The `catalog-governance` evidence is enforced by validation rule **18** on
control **PM-5(1)** (Inventory of Personally Identifiable Information). It
requires every catalog service to have at least one table, zero unowned and zero
unclassified tables, 100% owner and classification coverage, and evidence no
older than one day. The legacy aggregate record `openmetadata:catalog` (the
earlier `no_tables` placeholder) was retired so validation evaluates only the
per-service records.

The Scanopy asset register refresh is available as
`docker compose exec -T app php artisan opengrc:assets:import -` (reads the
Scanopy `/api/v1/hosts` JSON from stdin; add `--dry-run` first). On 29 December
2026 it enriched 18 existing assets, added 32 discovered hosts (56 total), and
did not overwrite existing values.

## Operations

```bash
ssh openmetadata
cd /opt/openmetadata
sudo docker compose ps
sudo docker compose logs --tail 100 openmetadata_server
sudo docker compose restart openmetadata-server
sudo nginx -t && sudo systemctl reload nginx
```

The VM boots on start (`onboot=1`), Docker is enabled, containers use
`restart: unless-stopped`, and Nginx is enabled. Reboots on 28 December 2026
verified the stack, TLS and OpenGRC source after boot.

### Backup

At minimum, dump the OpenMetadata database and preserve certificates, secrets
and `.env`:

```bash
cd /opt/openmetadata
sudo docker compose exec -T postgresql pg_dump -U postgres openmetadata_db | gzip > ~/openmetadata-db-$(date +%F).sql.gz
sudo docker compose exec -T postgresql pg_dump -U postgres airflow_db | gzip > ~/airflow-db-$(date +%F).sql.gz
sudo tar -czf ~/openmetadata-secrets-$(date +%F).tar.gz -C /opt/openmetadata certs secrets .env
```

Store backups encrypted/restricted. A daily backup cron is installed at
`/etc/cron.d/openmetadata-backup` (03:30 UTC) running
`/usr/local/sbin/openmetadata-backup.sh`; it writes database dumps and a
root-only config/secrets archive into `/opt/openmetadata/backups` (mode 700)
and keeps 14 days of files. It was run once on 28 Dec 2026 successfully.
Proxmox snapshots/backups of VM 1091 cover the Elasticsearch and volume state;
restore a backup into a scratch stack before relying on it.

### Rollback / removal

The service is not a dependency of OpenGRC; disabling source 7 stops catalog
evidence collection without affecting the console. To remove the deployment,
disable the source in OpenGRC, stop and back up VM 1091, then remove the VM, its
`FasterContainers` disk and the internal DNS A record during a maintenance
window. Delete the Authentik provider/application and policy binding as well.

## Remaining follow-ups

1. Configure OpenMetadata ingestion connectors for approved business data
   stores (read-only roles; keep credentials in a secrets manager/OpenBao where
   possible). `ocr-prod` labdb needs an explicit allowlist decision first.
2. Add monitoring/alerting for `FasterContainers` capacity and backup failure.
3. Connect a discovery scan source: the OpenGRC asset register has 19 assets,
   all provisionally owned by `rob@swocts.com` and active, but
   `assets.coverage` remains `0/19` because the metric counts assets with a
   fresh discovery capture and no discovery source is connected.
4. Enrol MFA for the OpenGRC `admin@swocts.com` account.
5. Remove the old private-CA certificate files and unused OpenGRC CA bundle
   once the OIDC/Let's Encrypt deployment is no longer expected to roll back.

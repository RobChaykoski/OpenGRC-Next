# OpenCyberRange labdb catalog ingestion

OpenMetadata's **OpenCyberRange Lab PostgreSQL** service is refreshed weekly
from `ocr-dev` with the read-only `openmetadata_reader` database role. The
`ocr-pg-gateway` on `ocr-prod` only accepts connections from
`172.16.16.44/32` (`ocr-dev`), so the workflow runs there rather than from the
OpenMetadata VM or `opengrc-prod`. No production allowlist widening is needed.

| Item | Value |
|---|---|
| Schedule | Sunday 03:20 UTC metadata ingest; Sunday 04:30 UTC auto-classification |
| Host | `ocr-dev` (`172.16.16.44`), user `ocrv2` |
| Workflow config | `/home/ocrv2/.config/ocr-labdb/metadata-ingest.yaml` (mode 600) |
| Ingest script | `/home/ocrv2/bin/ingest-ocr-labdb.sh` (mode 700) |
| Log | `/home/ocrv2/ocr-labdb-ingest.log` (mode 600) |
| Source | `ocr-prod` `labdb` at `172.16.16.41:5432`, role `openmetadata_reader` |
| OpenMetadata service | `OpenCyberRange Lab PostgreSQL` (`https://openmetadata.swocts.com/api`) |

The workflow file contains the read-only database password and the
OpenMetadata bot JWT, so both the config and log are owner-only and must never
be copied into the repository, tickets or chat. The password comes from
`/home/rchaykoski/openmetadata-ocr-db-password.txt` on `ocr-prod` (mode 600);
the bot token is the same OpenMetadata bot JWT used by
`/home/ocrv2/.config/ocr-labdb/auto-classification.yaml` and is mirrored at
`/opt/openmetadata/secrets/opengrc-bot-token.txt` on the OpenMetadata VM.

The schedule feeds the existing classification job: metadata is ingested at
03:20 UTC, OpenGRC's daily catalog resync runs at 04:15 UTC, and
auto-classification tags the refreshed tables at 04:30 UTC. The weekly tag
updates are picked up by the following daily resync.

## Files in this directory

- `ingest-ocr-labdb.sh` — reference copy of
  `/home/ocrv2/bin/ingest-ocr-labdb.sh` on `ocr-dev`.
- `metadata-ingest.yaml.tmpl` — workflow shape with placeholders. Populate
  `__LABDB_PASSWORD_JSON__` and `__BOT_JWT_JSON__` with JSON-quoted values on
  the host; do not commit a rendered file.

Crontab on `ocr-dev`:

```cron
20 3 * * 0 /bin/bash /home/ocrv2/bin/ingest-ocr-labdb.sh
30 4 * * 0 /bin/bash /home/ocrv2/bin/classify-ocr-labdb.sh
```

## Run and verify

```bash
ssh ocr-dev ~/bin/ingest-ocr-labdb.sh
ssh ocr-dev "tail -30 ~/ocr-labdb-ingest.log"
```

The log must report `Errors: 0` and `Success %: 100.0`. Do not print the
workflow file or search the log for the password/token; check for accidental
leakage with a boolean comparison instead.

On 30 December 2026 the manual scheduled-code run completed in 1m 03s with 508
records processed, 0 errors and 100% success. OpenGRC source 7 collection can
then be verified from `opengrc-prod`:

```bash
cd ~/opengrc
docker compose exec -T -e HOME=/tmp app php artisan opengrc:evidence:collect --source=7 --dry-run
```

When the OpenMetadata bot token is rotated, update both `metadata-ingest.yaml`
and `auto-classification.yaml` on `ocr-dev` together with the OpenMetadata
workflows and OpenGRC source 7.

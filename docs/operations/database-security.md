# Database security baseline — current estate

This is the working baseline for the live databases and data stores. It is not
a claim that every control is complete; gaps are listed explicitly.

## Inventory and exposure

| Store | Host | Data | Exposure / notes |
|---|---|---|---|
| OpenGRC MySQL 8.4 | `opengrc-db-1` on VM 1088 | GRC registers, evidence ledger, audit, users, DLP metadata, checkout approvals, stock schema | Container port not published to LAN; app/worker reach it on the Compose network. Backups land in `/home/rchaykoski/db-backups`, GPG-encrypted (`.gpg`) and mode `600`; private key is stored in OpenBao `secret/opengrc/backup-encryption`. |
| OpenMetadata PostgreSQL | VM 1091 container `openmetadata_postgresql` | Catalog entities, users/owners, classification tags, service connections (Fernet-encrypted passwords), workflow/Airflow metadata | Container port 5432 internal only. API is public behind NPM/TLS; DB credentials in `/opt/openmetadata/.env` root-only. Service connection configs include encrypted credentials. Scheduled backup restore drill passed 30 December 2026; backups are GPG-encrypted using the published OpenGRC backup key (private key in OpenBao). |
| OpenMetadata Elasticsearch | VM 1091 | Search index of catalog metadata | Internal only; part of OpenMetadata backup/VM snapshot. |
| OpenBao Raft | CT 111 container `openbao` | Encrypted secret values, policies, audit config | Bound `172.16.16.11:8200` internal TLS only. File audit enabled, HMAC secret values; root token offline. Container does not auto-unseal. |
| Authentik PostgreSQL | OCR host `172.16.16.41` | Identity users, groups, providers, sessions/events, password hashes | Container internal/network-restricted; Authentik UI/API behind TLS. Single instance today; backups exist (DB dumps); restore drill passed 30 December 2026 with fresh mode-600 dump. |
| Vaultwarden work + personal | CT 101 (`vault.swocts.com` and `vault-personal.swocts.com`) | Human vault items (client-side encrypted), account metadata, attachments | Separate DBs; daily GPG-encrypted archive covers both work `/vw-data` and personal `/vw-data-personal` (verified restore 31 Dec 2026); offsite copy on `Backup_Share/vaultwarden`. |
| Vaultwarden automation sidecar SQLite | CT 101 `/opt/vaultwarden-api` | Managed credential inventory metadata | Root-only config/env; SQLite reports; do not expose sidecar beyond internal network. |
| Scanopy PostgreSQL | CT 100 | Network host/service inventory | LAN-only stack; API key scoped. |
| PatchMon DB | VM 1088 stack | Patch status/host inventory | Internal service; read-only connector credentials. |
| GoPhish DB | OCR host | Campaign/group metadata | Internal only; least-privilege API key. |
| Wazuh indexer / manager | host `172.16.16.5` | Security alerts, agent/SCA data | Manager API behind NPM TLS; indexer internal. |
| Reporting archive | VM 1088 `/home/rchaykoski/reporting/data` | JSON/PDF/HTML reports, normalized inventories and identity events | 30-day retention; normalised data includes user emails/events and host inventories; archive dir should remain mode 700. |
| Device/credential metadata | OpenGRC | `non_human_identities`, `secret_checkouts`, `openbao_audit_events`, `assets` backup/rotation fields | Checksummed ingestion, tokens never stored; 489 active catalog tables after system-schema exclusion. |
| labdb / Parallax | OCR lab PostgreSQL / local SQLite | Lab users/courses and UAP analysis data | Cataloged in OpenMetadata; read-only DB role for ingestion; classification baseline needs owner review. |
| ODE PostgreSQL (production) | VM 1088 container `discovery-db-1` | Pre-movement checks, agent tokens, integration outbox, discovery assets | Container-internal only; API behind NPM TLS at `discovery.swocts.com`; daily `discovery-YYYY-MM-DD.sql.gz.gpg` encrypted backup to `/home/rchaykoski/db-backups` (7-day retention, mode 600). |
| ODE local PostgreSQL | workstation Docker | Local dev scans/evidence; 1 user/asset, no production data | Local development only; production API is deployed on VM 1088. |

## Verified 30 December 2026

- No database container publishes its database port on a wildcard host
  interface on VM 1088, VM 1091 or OCR host: OpenGRC MySQL `3306/tcp`,
  OpenMetadata PostgreSQL `5432/tcp` and Elasticsearch `9200/9300/tcp`, and
  Authentik PostgreSQL `5432/tcp` are container-internal only. OCR host does
  publish `172.16.16.41:5432` (OCR `ocr-pg-gateway`, restricted to the
  `ocr-dev` host allowlist) and `172.16.16.41:6379` (`ocr-redis-gateway`).
- OpenMetadata Postgres roles: `postgres` (superuser), `airflow_user` and
  `openmetadata_user` (both non-superuser application logins). OpenGRC MySQL
  has only `opengrc_user@%` outside the built-in system users.
- `/home/rchaykoski/db-backups` was tightened to `700`, new dumps are written
  `600`, and `/home/rchaykoski/opengrc-backup.sh` now sets `umask 077`. A fresh
  dump was restored successfully into a scratch `mysql:8.4` container (165
  tables, 206 migrations, 627 data-asset rows). Some pre-existing root-owned
  storage tarballs remain `644` because the deployment user has no passwordless
  sudo; root should correct or remove them.
- ODE production PostgreSQL was deployed on VM 1088 (`discovery-db-1`,
  container-internal only) with a daily mode-600 dump to
  `/home/rchaykoski/db-backups/discovery-YYYY-MM-DD.sql.gz` (7-day retention;
  initial dump 27,380 bytes; restore drill/encryption still pending). The API is
  bound to `172.16.16.88:8081` behind NPM host 83 / Let's Encrypt cert 121.
- OpenMetadata PostgreSQL restore drill: the scheduled
  `openmetadata-db-20261230-033001.sql.gz` backup (4,457,314 bytes) restored
  into a scratch `openmetadata_restore_test_*` database on
  `openmetadata_postgresql` with `psql -v ON_ERROR_STOP=1`; 0 errors and
  233 public tables, with current-matching counts (`table_entity` 627,
  `user_entity` 20, `database_entity` 9, `dbservice_entity` 3). The temporary
  database was dropped and all OpenMetadata backup files were normalized to
  mode 600 (including one older 644 dump).
- Authentik PostgreSQL restore drill: a fresh compressed dump
  `/home/rchaykoski/authentik/authentik-db-20261230-post-branding.sql.gz`
  (16,206,278 bytes, mode 600) and the earlier 77,749,304-byte pre-branding
  dump were restored into scratch `authentik_restore_test_*` databases on
  `authentik-postgresql-1` with `psql -v ON_ERROR_STOP=1`; both completed with
  0 errors and 230 public tables, 777 migrations with matching head. The fresh
  dump restored current row counts exactly (5 users, 20 applications, 20
  providers, 15 flows); the older dump has 8 users / 23 applications as
  expected from the pre-branding-cleanup state. Temporary databases were
  dropped and all Authentik `authentik-db-*` dumps were set to mode 600.
- OpenGRC checkout broker token copied root-only to CT111
  `/opt/openbao/secrets/checkout-broker-token.txt` (mode 600).
- Three inactive Authentik test accounts (`test.instructor`, `test.learner`,
  `test.platform.admin`) remained on 30 December: the Reporting Authentik
  token was read-only and deletion returned 403. (Resolved by 31 December —
  the accounts are no longer present; see below.)

## Verified 31 December 2026

- **CP-9 closure**: the nightly Proxmox backup job completed OK on 31 Dec;
  `backup-verification-v2` (CP-9(1), rule 40) and CP-9(2) (rule 10) validate
  **Effective** on live evidence. Finding 77 auto-resolved; the superseded
  old-rule finding 75 was resolved with a supersession note (rule 9 is
  disabled). The `parallax` asset record (id 59, CT 113, `10.16.60.20`) was
  created and mapped; the backup-verification rerun (evidence 2575) posted all
  **25** devices with zero unmapped.
- **Scheduled restore drills** (reference copies in
  `docs/operations/restore-drills/`):
  - OpenGRC: `/home/rchaykoski/opengrc-restore-drill.sh` on VM 1088 runs weekly
    Sunday 04:15 UTC (cron log `~/restore-drill.log`). It fetches the backup
    private key from OpenBao at run time using a root-only, path-scoped
    `opengrc-backup-restore` token (periodic 720 h, renewed by
    `/usr/local/sbin/openbao-renew-opengrc-tokens.sh` on pve3), decrypts the
    latest dated `opengrc-YYYY-MM-DD.sql.gz.gpg`, restores into a throwaway
    `mysql:8.4` container, compares table/migration/`data_assets` counts with
    live, and removes the container and temp files. Manual run passed:
    **171 tables, 213 migrations, 627 data_assets** restored from the
    03:30 UTC backup (one migration behind live because migration 214 was
    applied after that backup; the next daily backup will include it; the
    script fails on table-count mismatch, migrations ahead of live or
    non-positive migration/`data_assets` counts).
  - OpenMetadata: pve3 root wrapper
    `/usr/local/sbin/openmetadata-restore-drill.sh` runs weekly Sunday 04:30
    America/Toronto (cron `/etc/cron.d/openmetadata-restore-drill`). It reads
    the same scoped key from OpenBao on pve3 and pipes it over SSH stdin to
    `/usr/local/sbin/openmetadata-restore-drill.sh` on VM 1091 (no private key
    stored on VM 1091); the remote script restores the latest
    `openmetadata-db-*.sql.gz.gpg` into a scratch PostgreSQL database, verifies
    table/`table_entity` counts and drops the scratch database. Manual run
    passed: **233 tables, 627 table_entity** restored.
  - Authentik: `/home/rchaykoski/authentik/authentik-db-backup.sh` on OCR host
    writes a mode-600 gzip dump daily at 02:20 UTC to
    `~/authentik/scheduled/` (14-day retention); weekly cron Sunday 04:45 UTC
    runs `~/authentik/authentik-restore-drill.sh`, which restores the latest
    dump into a scratch database with `ON_ERROR_STOP=1`, checks public table
    and `django_migrations` counts, and drops the scratch database. Manual run
    passed: **230 tables, 777 migrations**. The latest restic snapshot
    (2026-12-31 05:42 UTC) includes a fresh `authentik-db.sql.gz` (gzip
    integrity verified) plus `vaultwarden-data.tar.gz` and
    `vaultwarden-personal-data.tar.gz`.
- **Vaultwarden backup**: the daily GPG archive now snapshots both `/vw-data`
  and `/vw-data-personal` (SQLite hot-backup + `PRAGMA integrity_check` for
  each before encrypting) and verifies decrypt/extract before keeping it.
  Restore drill on the new archive passed: work DB integrity ok (4 users,
  403 ciphers, 3 orgs), personal DB integrity ok (1 user, 91 ciphers); the new
  archive was verified and copied offsite (`Backup_Share/vaultwarden/daily`,
  17 daily archives). The stale
  `C:\Users\rob\.config\swocts\personal-vault-credentials.txt` was deleted
  after the 29 Dec password/TOTP confirmation. Remaining: the four work
  accounts have no TOTP rows and no SSO `external_id` link yet while
  `SSO_ONLY=false`; enrol TOTP or link SSO (and decide how to protect the
  automation account) before claiming work-vault MFA is enforced.
- **ODE token**: the scheduled RTX token renewal automation
  (`aut_2cae20c42001trWAohwFgy4yVw`, due 2027-01-05T12:00Z before the
  2027-01-07 expiry) is active and the renewal script compiles; the old
  `/home/rchaykoski/agent-token.txt` file is already gone.
- **Authentik identity posture**: the three `test.*` accounts from the
  30 December note are absent today (`ak shell` lists only `AnonymousUser`,
  the outpost service account, `akadmin`, `swocts` and `homepage-monitor`).
  Re-ran `infra_evidence_audit.py` (evidence 2616-2621) and
  `opengrc:evidence:validate` (assessment run 130): identity-posture passed
  (`testUsers=0`, `inactiveUsers=0`, `usersTotal=4`), no identity findings
  remain, and the container-posture stream remains failed on its known
  host-network containers (`artex-ingress-guard`, `artex-egress-guard-1`).

## Required controls (baseline)

1. **Network isolation** — bind DB ports to loopback/private interface only;
   never publish DB ports to the internet. Keep app and DB on a dedicated
   network or firewall allowlist. Verify with `docker ps`/`ss -lntp` after every
   change.
2. **Separate least-privilege roles** — one account per app/consumer (OpenGRC,
   OpenMetadata reader vs ingestion, Evidence connectors, backup, monitoring).
   No shared admin/superuser accounts for routine use. Read-only roles for
   catalog/scanners; revoke unused grants.
3. **Credential hygiene** — unique high-entropy passwords, no defaults, stored
   in OpenBao/Vaultwarden/root-only env files; rotate on owner schedule; no
   credentials in git, logs, reports or tickets.
4. **Encryption** — TLS for every cross-host DB/API connection (verify
   certificates; no sslmode=disable for production where supported); encrypt
   storage and backups (LUKS/Proxmox encryption, restic, GPG); keep keys
   separate from backups. Application field encryption only for secrets.
5. **Backups and restore proofs** — encrypted backup before each schema/data
   change, checksums/manifests retained, offsite copy, and scheduled restore
   drill into a scratch host. A backup without a restore test is not proven.
6. **Audit and monitoring** — enable DB/application audit where available
   (OpenBao file audit shipped to Wazuh; OpenGRC audit ledger); alert on failed
   authentication bursts, unusual outbound connections, disk/quorum/seal
   failures, backup staleness and certificate expiry. Restrict audit access.
7. **Minimisation and retention** — do not store raw values in evidence/DLP
   tables; delete synthetic calibration or test data from production registers;
   enforce retention (reports 30 days, API conversation metadata 30 days,
   evidence/DLP per policy). Exclude system schemas from data-asset inventory.
8. **Patch and dependency hygiene** — monthly patch window; review lockfiles,
   SBOM and license/provenance checks; run `composer audit`, `npm audit`,
   reporting tests and migration manifest checks before deploy. Do not bump
   majors inside feature work.
9. **High availability only after change rate settles** — current OpenBao,
   Authentik and NPM are single instances. Backups + restore runbooks first;
   then 3-node OpenBao Raft, Authentik replicas + PostgreSQL failover, and dual
   ingress proxies. Never start the stale VM 1038 OpenBao copy beside CT111
   (same Raft cluster ID).

## Immediate hardening actions

- ~~Encrypt `/home/rchaykoski/db-backups` at rest and restrict to owner-only
  permissions~~ (31 Dec 2026: all existing and future backups on VM 1088 and
  OpenMetadata VM 1091 are GPG-encrypted; private key stored in OpenBao
  `secret/opengrc/backup-encryption`, public key on backup hosts only;
  decrypt+gzip verification passed on pve3). Keep an offline copy of the
  backup private key with the OpenBao recovery shares.
- Complete the offline OpenBao recovery-share copy (pve3-only today; requires
  physical offline media/operator custody).
- ~~Verify Vaultwarden GPG backup restore and delete stale plaintext
  credential/export files~~ (31 Dec 2026: daily archive now covers work and
  personal data, restore verified, offsite copy updated, stale personal
  credentials file deleted). Remaining: enrol TOTP or link SSO for the work
  accounts (currently no TOTP/SSO link while `SSO_ONLY=false`).
- Review `openbao_audit_events` for `unapproved_manual_access` and
  `break_glass` events; promote unexpected access to a finding/risk. The live
  end-to-end checkout check on 30 December 2026 produced `manual_authorized`
  for the approved path read and `manual_unapproved` for a denied cross-path
  read, confirming the classifier and shipper work.
- Confirm OpenGRC `APP_KEY` backup and secret-store root tokens are offline and
  not in any repo/browser export.
- Move Authentik/OpenBao/NPM off shared CT111 failure domain when topology work
  resumes; until then rehearse restore and document RTO/RPO.

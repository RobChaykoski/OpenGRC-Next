# Masking and encryption tools

OpenGRC does not invent cryptography. It uses platform primitives and keeps
sensitive values out of places where they do not belong.

## Encryption in use

| Layer | Mechanism | What it protects |
|---|---|---|
| Transport | Let's Encrypt TLS at NPM/Nginx, verified TLS to OpenMetadata/OpenBao/Wazuh/Scanopy/Reporting | Credentials and data in transit; certbot renewals via Cloudflare DNS-01 with token from OpenBao |
| Application secrets | Laravel `encrypted` casts / `APP_KEY` for `assets.license_key`, `evidence_sources.configuration`, `secret_checkouts.openbao_accessor`; OpenBao KV v2 for connector credentials | Secrets at rest in the OpenGRC database; connector tokens fetched at runtime by `OPENBAO_SECRETS_TOKEN` |
| OpenBao | Raft storage barrier encryption; file audit device with HMAC-hashed secret values; root token offline; checkout broker mints one-use path-scoped read tokens | Machine secrets and checkout audit |
| Vaultwarden | Client-side vault encryption; separate work (`vault.swocts.com`) and personal (`vault-personal.swocts.com`) databases; GPG-encrypted daily archive covers both work and personal data (verified restore 31 Dec 2026) | Human passwords and TOTP seeds; personal/work separation |
| Backups | Restic encrypted repository; GPG-encrypted Vaultwarden archive; GPG public-key encryption for OpenGRC/ODE (VM 1088 `db-backups`) and OpenMetadata backups (private key in OpenBao `secret/opengrc/backup-encryption`, public key only on backup hosts); Proxmox VM backups (encryption target pending) | Backup copies at rest/offsite |
| Evidence integrity | SHA-256 payload hash on evidence, append-only evidence/audit ledger, checksummed OpenBao audit batches and asset posture API | Tamper/corruption detection on ingested records |

## Masking in use

- **OpenGRC DLP:** matched values are never stored or logged. Findings store
  labels, severity, action, actor and a content hash only. DLP upload/AI scans
  use the native regex recognisers and optional local Presidio analyzer.
- **OpenGRC UI/API:** `license_key` is encrypted and password-masked in the asset
  form; checkout tokens are shown once and never stored; OpenBao audit views show
  metadata only.
- **OpenMetadata:** PII tags mask sample-data display in the UI; auto
  classification runs with `storeSampleData: false`; sensitive credential/token
  tables are excluded from sampling. Custom `SWOCTS` labels are deterministic
  metadata-only rules.
- **Endpoint pre-movement (ODE):** responses carry decisions, detector names,
  categories and a content SHA-256; no content or match preview is stored or
  returned. The endpoint CLI prints decisions only, never content.
- **Reporting:** report exports omit API keys/passwords/session secrets and raw
  payloads; the data map states the redaction map. Normalize functions strip
  matched values.

## Recommended additional tools

1. **Microsoft Presidio (MIT), local only** — already supported as optional
   `PRESIDIO_URL` analyzer in OpenGRC; add a local sidecar in Compose for richer
   PII detection and Presidio anonymizer where redaction is needed. Never point
   it at a third-party API for production data.
2. **Database volume encryption** — LUKS or provider disk encryption for the
   MySQL/PostgreSQL/Vaultwarden/OpenBao hosts, and encrypted Proxmox backup
   storage. Application-level encrypted casts cover only selected fields; they
   do not replace disk/backup encryption.
3. **Vaultwarden** — keep personal and work databases on separate volumes,
   enforce 2FA/SSO, rotate the admin token, and keep the GPG-encrypted backup
   offsite. The personal account has TOTP enrolled; the four work accounts have
   no TOTP rows and no SSO external-id link yet while `SSO_ONLY=false`, so
   operator enrolment/linking is still required. The stale personal bootstrap
   credentials file was deleted on 31 Dec 2026; do not restore old plaintext
   Vaultwarden exports.
4. **Key management** — OpenBao transit/KMS or a controlled offline key for
   backup encryption; store recovery shares offline in two locations (OpenBao
   recovery-share copy is still an operator action). Never put `APP_KEY`, root
   tokens or unseal shares in git, chat or tickets.

## Rules to keep

- No secret value in logs, error messages, HTML, AI prompts or reports.
- No raw uploaded file or sampled row stored in evidence/finding tables; store
  hashes, counts, labels and private-disk artifact references.
- Every externally ingested JSON has a server-verified checksum; authenticated
  tokens are client-bound and scoped.
- New fields that hold credentials must use an encrypted cast and be excluded
  from `$hidden`/API serialization and activity logging.
- Test negative paths: corrupted checksum, tampered payload, wrong scope, missing
  token, cross-tenant access.

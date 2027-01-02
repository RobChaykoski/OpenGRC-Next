# Estate review — data, metadata, privacy, security, performance, design

Recorded 2 January 2027 UTC for the OpenGRC / GoPhish / ARTEX changes. This is
a review record, not a certification. The standard applied is OpenGRC's own
evidence standard (`docs/grc/evidence-standard.md`), ADR 0040 (no invented
thresholds), ADR 0050 (aggregate-only GoPhish evidence), ADR 0082 (local-LAN
sign-in and risk step-up), and the security loop in `AGENTS.md`.

## Review matrix

| Dimension | What was checked | Finding / control | Follow-up |
|---|---|---|---|
| **Data** | What OpenGRC and Reporting store from GoPhish; what ARTEX verifier reads | GoPhish campaign evidence contains aggregate counts, rates and dates only; no target/result/timeline rows, template HTML or landing-page HTML. The new `security-testing` snapshot contains only check results, status codes, redirect hosts, header booleans and a campaign count. | Campaign 4 is completed; keep future campaigns under the awareness runbook and complete them before treating aggregates as assurance. |
| **Metadata** | Evidence hashes, ids, provenance, source naming | Evidence is canonicalised and SHA-256 verified at ingestion; snapshots are append-only, replay-idempotent and superseded by later `capturedAt`. GoPhish external ids are stable; the new ARTEX verifier uses stable `artex-gophish-posture`. | Do not hand-edit evidence records; use re-collection or a new snapshot. |
| **Privacy** | Personal data paths in GoPhish, OpenGRC, Reporting, ARTEX | GoPhish holds target PII and keeps it; all landing pages have `capture_credentials=0` and `capture_passwords=0`. Reports and OpenGRC evidence are aggregate-only. The ARTEX skill forbids reading target rows, timelines, templates/landing HTML or submitting forms. | Scheme remains synthetic/consented cohort with BRC approval; credential capture stays disabled. |
| **Security** | SSO, API auth, source allowlist, key storage, error paths | All four browser surfaces use Authentik (OpenGRC/Reporting native OIDC; GoPhish/ARTEX forward-auth). GoPhish API is source-allowlisted, key-protected, GET/HEAD-only (other methods 405), and blocks GoPhish 0.12.1's state-changing `GET /api/campaigns/{id}/complete` with 405. OpenGRC/Reporting now use a dedicated non-admin `awareness-operator` key; old reader deleted; admin API key rotated out of connectors. Machine credentials come from OpenBao or mode-600 env files; the verifier never logs keys or tokens. | Keep source allowlist and both guards; review remaining GoPhish 0.12.1 state-changing endpoints before any future expansion. |
| **Performance** | Collection cadence, report generation, page queries, verifier runtime | GoPhish in-progress snapshots created a new OpenGRC record each hourly run; completed campaigns deduplicate. Campaign 4 is now Completed, so hourly churn should stop. Reporting now distinguishes active vs completed campaigns, avoiding false readings. The verifier issues a handful of bounded, unauthenticated/read-only probes with short timeouts. Beyond-baseline page uses the existing summary plus one grouped distinct query. | Expect no hourly churn from completed campaigns; approve and run a synthetic-cohort campaign for representative sample size. |
| **Design** | New GRC view and empty/error states; dark/light; labels | New **Beyond baseline** view under Assurance uses the shared command-center hero, stat cards, framework selector, signal legend, accent-topped outcome cards, explicit "not a certification" disclaimer and next-step empty state. All strings are in `lang/en/beyond_baseline.php`; badges are text, not colour-only. | Opened in tests for empty, populated and framework-switch states; perform a visual check in both themes next time an operator is in the UI. |
| **Standard** | Tests, formatting, static analysis, migrations, evidence rule | New service/page tests cover beyond-baseline criteria, stale exclusion, viewer access, framework switching and empty catalogue; the interface consistency test includes the page. Pint and PHPStan pass on the changed files. No schema change, so no migration or manifest change. | Keep rule 47 thresholds a BRC decision; add `verdict=passed` to rule 48 when source 30 is aligned. |

## What "beyond baseline" means in the GRC tool

The new **Beyond baseline** page (`Assurance → Beyond baseline`, slug
`beyond-baseline`) highlights outcomes that are more than paper controls. An
outcome is included only when all of these are true at read time:

- linked controls exist and there is current evidence;
- the evidence is not stale for the outcome's cadence;
- the latest current validation result is **Effective**;
- the evidence is automated (machine-collected or validation-backed);
- a linked control has an enabled validation rule (monitored).

Additional signals explain the strength: **Multi-source** (at least two
independent evidence sources), **Cross-framework** (the outcome maps to at
least three frameworks), and **Proactively tested** (includes active testing or
assurance evidence such as simulations, patch verification, behaviour detection
validation, credential rotation or backup verification). Passing validations,
automated evidence and proactive testing counts are shown across the selected
framework so progress is visible without hiding failing outcomes in the
assurance matrix.

The page deliberately does not create a new percentage score or a compliance
claim; the assurance score remains component-based and the matrix remains the
system of record for gaps and failing validations.

## ARTEX and GoPhish integration

- Added ARTEX skill `gophish-awareness-safety` with explicit read-only,
  no-target-data, no-HTML and no-send boundaries.
- Added `tools/artex-gophish/gophish_verify.py` (deployed to
  `/home/rchaykoski/artex-opengrc/`) to verify Authentik SSO redirects, HSTS /
  frame / nosniff headers, unauthenticated API rejection, authenticated
  aggregate campaign read and GET-only proxy enforcement (POST/PUT/DELETE 405),
  then post a metadata-only `security-testing` snapshot to OpenGRC.
- Documented the SSO and machine API paths for OpenGRC, GoPhish, ARTEX and
  Reporting in `docs/integrations/artex-gophish.md`.
- Operational gaps remaining after the 2 January migration: rule 47 awaits
  BRC thresholds and rule 48 awaits `verdict=passed` plus source alignment; a
  synthetic-cohort campaign still needs approval/run; SMTP
  `ignore_cert_errors` and external HTTPS landing review remain.

## GoPhish least-privilege migration applied (2 January 2027 UTC)

- Created non-admin `awareness-operator` (role `User`, id 3) and moved all
  awareness objects to it: 2 campaigns, 3 groups, 7 pages, 7 templates,
  2 SMTP profiles, 2 results. Old `opengrc-reader` account deleted; admin
  account retained break-glass. Admin API key rotated; old key returns 401 and
  new key is mode-600 at `~/gophish/admin-api-key.txt` on `ocr-prod`.
- Updated OpenBao `secret/opengrc/gophish-api` and Reporting `.env`
  `GOPHISH_KEY` to the operator key; OpenGRC dry-run and Reporting collect 2
  campaigns. Reporting `.env` backup `.env.bak-before-operator-key-20270102`
  mode 600. SQLite backup before migration
  `~/gophish/data/gophish.db.bak-before-operator-migration-20270102` (integrity
  ok).
- Completed campaign 4 at `2027-01-02T01:25:13Z`. GoPhish 0.12.1 exposes
  campaign completion as a state-changing GET; added a proxy block returning
  405 for `/api/campaigns/{id}/complete` and extended `gophish_verify.py` to
  **7/7 checks passed**, posting OpenGRC evidence **3601** (hash prefix
  `2d1213ded420`). OpenGRC collected completed campaign 4 as evidence **3602**.
- All 12 Reporting reports regenerated and 12/12 manifests verified (gap
  `gap-analysis-20270102-013034-f856`); `GAP-OPS-002` is accurate:
  **2 completed campaigns, 2 recipients sent, test-sized sample**.
- All 7 landing pages retain `capture_credentials=0` and
  `capture_passwords=0`; both campaigns are Completed and owned by operator 3.

## Follow-up fixes applied (2 January 2027 UTC)

- **Privacy/redaction:** `GophishConnector` now redacts email patterns in
  campaign/group/template/landing-page names to `[redacted-email]` and skips
  active campaigns by default (`include_active=false`); permanent tests cover
  both. Campaign 4 was renamed to remove the email from its name. Four earlier
  `awareness-training` records (3469, 3524, 3565, 3602) predate the redaction
  and remain in the append-only ledger as historical records; do not edit
  immutable evidence.
- **Rules:** migration
  `2027_01_02_010000_codify_gophish_awareness_and_posture_rules.php` codifies
  `gophish-awareness-v2` (production rule 52: completed, sent>=10,
  clicked<=10%, submitted<=2%, reported>=20%, age<=190d; provisional BRC
  defaults, currently Failed with 2 findings because the sample is 2 recipients),
  `vishing-awareness-v2` (rule 54: adds `verdict=passed`, Effective), and
  `gophish-posture` (rule 53: requires 8/8 checks, failed=0, skipped=0, age<=14d,
  Effective on evidence 3604).
- **Asset/NHE:** created OpenGRC asset **60** `gophish`
  (`gophish.swocts.com`, `172.16.16.41`); `gophish_verify.py` now links evidence
  to it and AT-2. Updated non-human identity **3** (`GoPhish awareness operator
  (production)`, rotated 2027-01-02, next 2027-04-02) and noted the posture
  verifier on NHE **35**.
- **Scheduling:** weekly `gophish_verify.py` crontab on `opengrc-prod` Sunday
  05:20 UTC (mode-600 log; crontab backup
  `~/crontab.bak-before-gophish-verify-20270102`); bounded ARTEX task template
  documented in `tools/artex-gophish/README.md`.
- **SSO/SMTP/headers:** narrowed GoPhish Authentik group to
  `swocts-awareness-operators` (contains `swocts` and `akadmin`);
  `smtp.dreamhost.com:587` certificate verified valid and profile `id=3`
  changed to `ignore_cert_errors=0`. Verified Prometheus `http_api` module
  already accepts `401/403`, so the GoPhish API probe is correctly configured;
  no probe change was needed.
- **Reporting:** GoPhish test-sized gap now states the provisional AT-2
  thresholds and posture evidence linkage; 64 Reporting tests pass; 12 reports
  regenerated/verified.
- **Model/UI:** Executive assurance page/PDF now include a Beyond baseline
  section with counts and top highlighted outcomes. OpenGRC app/worker image
  `sha256:a360465ac8bf…`; doctor 22 pass; migrations 219 applied, 0 pending,
  checksums verified.
- **Follow-up (2 January 2027):** NPM host 67 custom location `^~ /landing`
  provides HTTPS landing URL `https://gophish.swocts.com/landing`; synthetic
  cohort expanded to 10 targets, external and internal-lab preflight both
  ready. Reporting now collects read-only GoPhish boundary posture (5 GET
  checks, no write methods) and shows a posture panel/`GAP-OPS-003` on failure;
  65 Reporting tests pass. `tools/artex-gophish/artex_gophish_task.py` adds the
  bounded ARTEX task helper with adaptive private-IP scope approval. OpenGRC
  command centre now includes ARTEX (probe 16/16 healthy). No campaign was
  launched; BRC/consent decision remains.

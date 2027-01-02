# Estate review — data, metadata, privacy, security, performance, design

Recorded 2 January 2027 UTC for the OpenGRC / GoPhish / ARTEX changes. This is
a review record, not a certification. The standard applied is OpenGRC's own
evidence standard (`docs/grc/evidence-standard.md`), ADR 0040 (no invented
thresholds), ADR 0050 (aggregate-only GoPhish evidence), ADR 0082 (local-LAN
sign-in and risk step-up), and the security loop in `AGENTS.md`.

## Review matrix

| Dimension | What was checked | Finding / control | Follow-up |
|---|---|---|---|
| **Data** | What OpenGRC and Reporting store from GoPhish; what ARTEX verifier reads | GoPhish campaign evidence contains aggregate counts, rates and dates only; no target/result/timeline rows, template HTML or landing-page HTML. The new `security-testing` snapshot contains only check results, status codes, redirect hosts, header booleans and a campaign count. | Keep Campaign 4 and future campaigns under the awareness runbook; complete campaigns before treating aggregates as assurance. |
| **Metadata** | Evidence hashes, ids, provenance, source naming | Evidence is canonicalised and SHA-256 verified at ingestion; snapshots are append-only, replay-idempotent and superseded by later `capturedAt`. GoPhish external ids are stable; the new ARTEX verifier uses stable `artex-gophish-posture`. | Do not hand-edit evidence records; use re-collection or a new snapshot. |
| **Privacy** | Personal data paths in GoPhish, OpenGRC, Reporting, ARTEX | GoPhish holds target PII and keeps it; all landing pages have `capture_credentials=0` and `capture_passwords=0`. Reports and OpenGRC evidence are aggregate-only. The ARTEX skill forbids reading target rows, timelines, templates/landing HTML or submitting forms. | Scheme remains synthetic/consented cohort with BRC approval; credential capture stays disabled. |
| **Security** | SSO, API auth, source allowlist, key storage, error paths | All four browser surfaces use Authentik (OpenGRC/Reporting native OIDC; GoPhish/ARTEX forward-auth). GoPhish API is source-allowlisted, key-protected and GET/HEAD-only (writes return 405). Machine credentials come from OpenBao or mode-600 env files; the verifier never logs keys or tokens. OpenGRC tokens are client-bound and ability-scoped. | Migrate GoPhish objects to a dedicated non-admin operator account and rotate the admin key; keep source allowlist and method guard. |
| **Performance** | Collection cadence, report generation, page queries, verifier runtime | GoPhish in-progress snapshots create a new OpenGRC record each hourly run; completed campaigns deduplicate. Reporting now distinguishes active vs completed campaigns, avoiding false readings. The verifier issues a handful of bounded, unauthenticated/read-only probes with short timeouts. Beyond-baseline page uses the existing summary plus one grouped distinct query. | Complete/archive the long-running campaign; expect no hourly churn from completed campaigns. |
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
- Operational gaps remain unchanged and are recorded honestly: GoPhish admin
  key is still used by OpenGRC/Reporting until a dedicated non-admin operator
  owns the awareness objects; campaign 4 is still in progress; rule 47 awaits
  BRC thresholds and rule 48 awaits `verdict=passed` plus source alignment.

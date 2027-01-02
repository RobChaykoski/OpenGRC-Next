# Gophish awareness evidence

This is the operator runbook for the Gophish connector, plus the reasons it reads
so little.

Gophish is a self-hosted, MIT-licensed phishing simulation service. It owns the
campaign: target groups, templates, sending, tracking and the raw event timeline.
OpenGRC consumes **one aggregate measurement per campaign** as evidence for the
awareness control that owns it.

See ADR 0050 for the decision and `docs/integrations/wazuh-evidence.md` for the
connector pattern this follows.

## What OpenGRC stores

One evidence record per campaign, from
`GET /api/campaigns/{id}/summary`. Nothing else is requested.

| Field | Example | Meaning |
|---|---|---|
| `external_id` | `gophish:campaign:7` | Stable per campaign |
| `evidence_type` | `awareness-training` | Used by validation rules |
| `asset` | `null` | A campaign is not an asset |
| `collected_at` | campaign `completed_date`, or now while it runs | When the measurement applies |
| `status` | `unknown` always | A rule decides pass or fail; see below |

Payload shape:

```json
{
  "source": "gophish",
  "campaign": {
    "id": 7,
    "name": "Q4 finance awareness",
    "status": "Completed",
    "template": "Payroll update",
    "landingPage": "Credential capture page",
    "groups": ["Finance"]
  },
  "stats": {
    "total": 120,
    "sent": 118,
    "opened": 60,
    "clicked": 14,
    "submittedData": 3,
    "emailReported": 21,
    "error": 2
  },
  "rates": {
    "openedPct": 50.8,
    "clickedPct": 11.9,
    "submittedPct": 2.5,
    "reportedPct": 17.8
  },
  "period": {
    "launchDate": "2026-10-01T13:00:00Z",
    "sendByDate": null,
    "completedDate": "2026-10-09T16:00:00Z"
  },
  "campaignAgeDays": 51,
  "aggregateOnly": true,
  "capturedAt": "2026-10-09T16:00:00Z"
}
```

What is **never** read into a payload:

- target email addresses, first/last names, positions, IP addresses, latitude and
  longitude (`results`)
- per-target event entries, browser user agents and submitted credentials
  (`timeline`, `details`)
- template HTML or landing-page HTML
- the SMTP sending profile and its headers

Rates use `sent` as the denominator, falling back to `total` when nothing has
been sent. `null` means "cannot be computed", never zero.

## Why the status is Unknown

A click rate is a measurement, not a verdict. The organisation decides what an
acceptable rate is, and that decision belongs in a validation rule, not in
connector code. Evidence type `awareness-training` is written for exactly this.

Create **Admin → System → Validation rules** against the awareness control
(`AT-2` in NIST 800-53, `A.7.2.2` in ISO 27001:2022, `CC1.4` in SOC 2):

```json
{
  "match": { "evidence_type": "awareness-training" },
  "assert": [
    { "path": "period.completedDate", "op": "exists" },
    { "path": "campaignAgeDays", "op": "lt", "value": 366 },
    { "path": "rates.clickedPct", "op": "lte", "value": 10 },
    { "path": "rates.submittedPct", "op": "lte", "value": 2 }
  ]
}
```

Adjust the numbers to the target your programme has actually agreed. A rule with
an invented threshold creates a comfortable false picture, which is the failure
mode ADR 0040 warns about.

## 1. Protect the Gophish console with Authentik

Gophish 0.12.x has no native OIDC or SAML login. Put the operator console behind
Authentik at the reverse proxy (Authentik proxy provider or forward-auth
outpost) instead of exposing Gophish's local login publicly:

- The browser-facing console (`/` and the Gophish admin paths) requires an
  Authentik session; map the allowed operators through an Authentik group.
- Keep the OpenGRC connector path (`/api/...`) reachable from the OpenGRC host
  only. Do not send the connector through the interactive Authentik login, and
  do not exempt `/api/` from network controls: restrict it by source address,
  keep TLS verification on, and use a dedicated Gophish API account.
- Gophish local users are still needed for API keys and first-line
  administration. Give them strong unique passwords and keep the administrator
  account out of the connector configuration.
- If the reverse proxy sets authentication headers, make sure it strips
  client-supplied copies before forwarding to Gophish.
- The reference deployment on `ocr-prod` runs an internal Nginx container in the
  Gophish Compose stack: the browser-facing port requires Authentik via the
  embedded proxy outpost (Nginx `auth_request` to `/outpost.goauthentik.io`),
  Gophish is not published directly, and `/api/` is allowlisted to the OpenGRC
  host and keeps its own Gophish API-key check. See
  `docs/operations/gophish-sso.md` for the deployed hosts, groups and rollback.

## 2. Create a read-only API key

Gophish has one API key per account, and the account must be able to read
campaigns. Use a dedicated account, not the administrator:

1. In Gophish, create a user (for example `opengrc-reader`) with campaign
   visibility limited to what the awareness programme owns.
2. Sign in as that user, open **Settings → Account settings**, and copy the API
   key.
3. Store the key in OpenGRC only. Rotate it when the account changes owners.

The connector sends the key in the `Authorization` header, which is what Gophish
expects. It does not use a bearer token.

## 2a. Account visibility and OpenGRC/Reporting configuration

GoPhish 0.12.1 scopes the API to objects owned by the API user unless the user
has the admin role. Creating templates, pages, groups, SMTP profiles and
campaigns as `admin` means a non-admin `opengrc-reader` key sees an **empty**
`/api/campaigns/` list even when campaigns exist.

Current production state (least-privilege migration applied 2 January 2027):

- A dedicated non-admin GoPhish operator account `awareness-operator` (role
  `User`, id 3) owns all awareness objects: 2 campaigns, 3 groups, 7 pages,
  7 templates, 2 SMTP profiles and 2 results. Its password is in
  `~/gophish/awareness-operator-password.txt` (mode 600) on `ocr-prod`.
- OpenGRC source 2 resolves `openbao://secret/opengrc/gophish-api`; that secret
  now holds the operator API key (rotated 2 January 2027). Reporting uses the
  same operator key in `.env` `GOPHISH_KEY` (backup
  `.env.bak-before-operator-key-20270102`, mode 600). Both readers verify
  2 campaigns; an OpenGRC dry-run collects 2.
- The old non-admin `opengrc-reader` account was deleted (its old key returns
  `401`) and `reader-password.txt` removed. The `admin` account remains for
  break-glass UI access; its API key was rotated on 2 January 2027 and stored
  mode-600 at `~/gophish/admin-api-key.txt` on `ocr-prod`; it is not used by
  connectors or Reporting.
- The GoPhish Nginx proxy restricts `/api/` to source hosts `172.16.16.88`
  (OpenGRC/Reporting), `172.16.16.96` (lab-status), loopback and the local
  Docker gateway, requires the GoPhish API key, allows only `GET`/`HEAD`
  (other methods return `405`), and explicitly blocks GoPhish 0.12.1's
  state-changing `GET /api/campaigns/{id}/complete` with `405`. Direct GoPhish
  admin API port `3333` is not published; only the proxy is. Backups:
  `~/gophish/proxy/nginx.conf.bak-before-api-get-only-20270102`,
  `...bak-before-block-complete-get-20270102` and
  `...bak-before-security-headers-20270102`.
- Migration tooling is in `tools/gophish/migrate_operator.py` (source) and
  `/home/rchaykoski/gophish/migrate-operator-20270102.py` (`ocr-prod`), with
  the verified SQLite backup
  `~/gophish/data/gophish.db.bak-before-operator-migration-20270102`.
- **Privacy/redaction and active-campaign handling:** the connector now
  redacts email addresses in campaign/group/template/landing-page names to
  `[redacted-email]` and skips active campaigns by default (`include_active=false`)
  so a long-running campaign does not create hourly evidence. Campaign 4 was
  renamed in GoPhish to remove an email address. The four historical
  `awareness-training` records created before the redaction (3469, 3524, 3565,
  3602) remain in the append-only ledger; do not edit immutable records.
- **SMTP/TLS:** DreamHost SMTP server certificate verified valid on 2 January
  2027; sending profile `id=3` updated to `ignore_cert_errors=0`. The internal
  SMTP sink (`id=1`) remains for local sink tests. Use an HTTPS landing
  hostname for any external simulation.
- **Codified rules and posture integration:** migration
  `2027_01_02_010000_codify_gophish_awareness_and_posture_rules.php` versions
  the awareness rule (`gophish-awareness-v2`: completed campaign, sent>=10,
  clicked<=10%, submitted<=2%, reported>=20%, age<=190 days; production rule
  **52**) and vishing rule (`vishing-awareness-v2` with `verdict=passed`;
  production rule **54**). The GoPhish posture rule (`gophish-posture`,
  production rule **53**, source `AppSec: artex`, control AT-2) requires a
  passing `artex.gophish-posture/v1` snapshot; the verifier now runs 11 checks
  (including the three landing bases), latest evidence **4145** (2 January
  2027) linked to asset **60** (`gophish`) is Effective. The sample-size/rate
  values are provisional defaults pending BRC ratification or a new rule
  version.
- **Historical evidence retention decision (2 January 2027):** do not retire
  `gophish:campaign:4`. Retirement is per source + external_id and would exclude
  the completed campaign from AT-2 validation without removing bytes from the
  append-only ledger; the four pre-redaction records (3469, 3524, 3565, 3602)
  are therefore retained unchanged under evidence immutability, with access
  restricted to internal GRC. Future ingestion is redacted. Revisit only if a
  formal retention decision or legal requirement calls for ledger archive;
  never edit immutable records directly.
- **Campaign preflight (2 January 2027):** `tools/gophish/campaign_preflight.py`
  on `ocr-prod` (`~/gophish/campaign-preflight-20270102.py`) checks cohort size,
  template/page/SMTP/capture flags and landing URL without reading target rows.
  The synthetic cohort was expanded from 6 to **10 synthetic targets**
  (`example.com`; DB backup
  `~/gophish/data/gophish.db.bak-before-cohort10-20270102`). NPM host 67 now
  serves the HTTPS landing base `https://gophish.swocts.com/landing` (custom
  location to GoPhish phish server `:8080`; same certificate 113). Preflight is
  **ready** for both the internal-sink lab profile (`--smtp-id 1`) and external
  DreamHost (`--smtp-id 3`, default landing URL now the HTTPS path). No campaign
  was launched or sent; BRC/consent approval must still be recorded separately.
- **Remaining BRC/awareness work:** ratify or revise the sample/rate
  thresholds, and run an approved completed campaign with an approved cohort
  (campaign 4 is completed; both campaigns are Completed but the sample of 2
  recipients is below the 10-recipient threshold and the rule correctly shows
  Failed with findings). See
  [`docs/operations/gophish-scenario-planning.md`](../operations/gophish-scenario-planning.md)
  for the current KL-SIM pairing, preflight status, campaign checklist and
  multi-domain readiness rules.

## 2b. Campaign lifecycle and measurement hygiene

- **Complete campaigns.** GoPhish only records `completed_date` when a campaign
  is completed (end of send-by window / campaign completion). An "In progress"
  campaign with no send-by date is re-collected on every hourly run and creates
  a new OpenGRC snapshot each hour; it also passes a weak rule even with one
  recipient. Use a defined send-by window and complete/archive the campaign
  when finished.
- **Treat only completed campaigns as awareness assurance.** In-progress
  snapshots are operational telemetry, not a control result. Since 2 January
  2027 the connector skips active campaigns by default (`include_active=false`)
  so a long-running campaign does not create an hourly snapshot; an operator can
  opt in with `include_active=true` for temporary telemetry. Email addresses
  embedded in campaign, group, template or landing-page names are redacted to
  `[redacted-email]` before the payload reaches the immutable ledger. The
  codified AT-2 rule requires a completed campaign, sample size >=10 and
  clicked<=10%, submitted<=2%, reported>=20% (provisional BRC defaults; older
  in-progress snapshots remain historical).
- **Simulation safety defaults:** keep `capture_credentials=0` and
  `capture_passwords=0` on every landing page (current pages are already set
  this way); use the synthetic cohort (`example.com`/consented addresses), not
  real staff lists; never use real corporate credentials in templates or
  landing pages; keep the operator console behind Authentik.
- **SMTP and links:** validate the sending profile certificate and prefer
  `ignore_cert_errors=0` when the provider presents a valid certificate;
  ensure SPF, DKIM and DMARC align for the From domain; use an HTTPS landing
  page hostname for any simulation that leaves the LAN rather than the internal
  `http://172.16.16.41:8080` landing URL.
- **BRC reporting:** report completion rate, report rate, click rate and
  submitted-credential rate for a completed, consented cohort; record the test
  window, approval/consent, template/theme and remediation/training follow-up
  alongside the aggregate evidence. Do not present a single self-test or an
  active campaign as programme effectiveness.

## 3. Configure the source

**Admin → System → Evidence sources → Create evidence source**

| Field | Value |
|---|---|
| Name | `Gophish awareness` |
| Type | `Gophish` |
| Enabled | on |
| API base URL | `https://gophish.example:3333` (the web root; `/api` is optional) |
| API token | the key from step 2; it is write-only in the UI |
| Primary control | `AT-2`, `A.7.2.2`, `CC1.4`, or whichever code your catalogue uses |
| Campaign lookback (days) | `180` |
| Max campaigns | `25` |
| CA bundle | path to a PEM if Gophish uses a private CA; TLS verification is never disabled |
| Timeout | `30` for a first run |

The base URL is operator-supplied. The connector refuses anything that is not
`http`/`https`, follows no redirects, and only issues GET requests.

## 4. Run a collection

```bash
php artisan opengrc:evidence:collect --source=<id> --dry-run
php artisan opengrc:evidence:collect --source=<id>
php artisan opengrc:evidence:validate
```

A campaign still running is measured with the collection time, so its counts keep
moving. A completed campaign is measured once at its completion date: collecting
again is a duplicate, not a second data point.

## 5. Read the record

**Admin → System → Evidence records**, filter by the source. A record shows the
aggregate counts, the rates, the campaign dates, and the payload hash. The
evidence browser is an internal system: campaign names and group names can still
describe an internal reorganisation, even without a person's identity.

## 6. Test matrix

| Case | How to produce it | Expected |
|---|---|---|
| Completed campaign | Run a small campaign to completion | One record, `completed_date` as `collected_at`, rates present |
| Running campaign | Collect while a campaign is in flight | New record per run, counts change |
| No campaigns | Empty Gophish instance | One `gophish:campaigns` record, reason `no_campaigns` |
| Summary unavailable | Revoke the key mid-run, or stop Gophish | `unknown`, reason `summary_unavailable`, other campaigns continue |
| Summary without stats | Point at an old Gophish build | `unknown`, reason `summary_incomplete` (never zero clicks) |
| Old campaign | Launch date older than the lookback | Skipped |
| Large estate | Hundreds of campaigns | Newest `max_campaigns` only |
| Wrong key | Change the token | Job fails with `401`; no evidence written |
| Self-signed TLS | Default Gophish certificate | Job fails with a certificate error; fix the certificate or set a CA bundle |
| Target identities | Inspect the stored payload | No email, name, IP, user agent or credential appears |

## 7. Privacy notes

- Gophish holds personal data by design: who was targeted, who clicked, and
  sometimes what they typed into a landing page. That data stays in Gophish,
  under Gophish's access control and retention.
- OpenGRC records a campaign-level aggregate. It cannot answer "who clicked",
  and it is not meant to. If an investigation needs that, it belongs in Gophish
  with the awareness owner, not in a governance system of record.
- Do not enable credential capture "because the evidence is only counts". The
  connector cannot see submitted values, but the campaign still collected them.
- Campaign and group names are stored. Use names that describe a programme or a
  department, not a person.
- The API key is encrypted at rest, never returned to the browser, and never
  written to a payload or a log.

## 8. Limits

Not implemented in this slice:

- Programmes that use a different simulator (KnowBe4, Proofpoint, GoPhish forks
  with a different API). They can submit the same `awareness-training` payload
  through the hash-verified evidence API instead of a connector.
- Per-user assignment or completion records. Training completion belongs to
  OpenCyberRange or the HR learning system (ADR 0002).
- Automatic campaign creation. OpenGRC does not start a phishing campaign; it
  reads one.
- Trend analysis across campaigns. The latest record per campaign is the unit;
  a trend report is a read model that does not exist yet.
- Evidence for report-and-delete programmes beyond `emailReported`. Report
  timing and the "reported within an hour" measure are not exposed by the Gophish
  summary endpoint.

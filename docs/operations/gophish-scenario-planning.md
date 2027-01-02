# GoPhish scenario planning and domain readiness

Status: working pack prepared 2 January 2027 for the next awareness scenario
meeting. It records the live read-only state checked on `ocr-prod`, the
available scenario pairs, the approval/measurement checklist and the rules for
adding extra landing or sending domains. **No campaign was created, launched or
sent by this check.**

Related: [`docs/integrations/gophish-awareness.md`](../integrations/gophish-awareness.md)
(operator runbook and evidence contract), [`docs/operations/gophish-sso.md`](gophish-sso.md)
(SSO, proxy and landing URL), [`tools/gophish/README.md`](../../tools/gophish/README.md)
(migration and preflight tooling).

## Live inventory (read-only check, 2 January 2027)

Verified directly against `/home/rchaykoski/gophish/data/gophish.db` in read-only
mode on `ocr-prod`:

| Groups | ID | Targets | Use |
|---|---|---|---|
| SWOCTS Awareness Internal Test Group | 1 | 1 | internal sink test |
| Koski Labs awareness target (20261231) | 2 | 1 | baseline test |
| Koski Labs Phishing Simulation - Synthetic Cohort | 3 | **10** | synthetic `example.com` cohort, ready for campaign |

| KL-SIM | Template ID / name | Landing page ID / name | Capture flags |
|---|---|---|---|
| 01 | 3 · KL-SIM 01 - Authentik MFA Reset | 3 · KL-SIM Landing 01 - Authentik MFA Reset | 0 / 0 |
| 02 | 4 · KL-SIM 02 - OpenGRC Policy Acknowledgement | 4 · KL-SIM Landing 02 - OpenGRC Policy Acknowledgement | 0 / 0 |
| 03 | 5 · KL-SIM 03 - Reporting Risk Brief Share | 5 · KL-SIM Landing 03 - Reporting Risk Brief Share | 0 / 0 |
| 04 | 6 · KL-SIM 04 - Vendor Invoice Payment Change | 6 · KL-SIM Landing 04 - Vendor Invoice Payment Change | 0 / 0 |
| 05 | 7 · KL-SIM 05 - Helpdesk Mailbox Quota | 7 · KL-SIM Landing 05 - Helpdesk Mailbox Quota | 0 / 0 |

Older generic objects (template/page/group IDs 1–2) are internal test/baseline
objects; all 7 landing pages still have `capture_credentials=0` and
`capture_passwords=0`.

| SMTP profile | ID | Host | `ignore_cert_errors` | Use |
|---|---|---|---|---|
| SWOCTS Internal SMTP Sink | 1 | `172.19.0.1:2525` | 1 | internal lab sink only; no real recipients |
| Koski Labs DreamHost SMTP (awareness 20261231b) | 3 | `smtp.dreamhost.com:587` | 0 | external delivery (certificate verified) |

Existing campaigns: **2** `SWOCTS authorised awareness test (internal sink)`
(Completed) and **4** `Koski Labs awareness baseline (20261231b)` (Completed).
Both are Completed; total sent across campaigns is 2, so rule 52 is correctly
Failed on the sample floor. Do not use these two as programme effectiveness.

### Preflight result for every KL-SIM pair

Read-only `campaign_preflight.py` run against both profiles with group 3:

- **External profile 3** + `https://gophish.swocts.com/landing` — **all 5 KL-SIM
  pairs ready, no blockers**.
- **Internal sink profile 1** + `http://172.16.16.41:8080` — **all 5 KL-SIM
  pairs ready, no blockers** (internal-sink lab delivery only).

Re-run before any launch; preflight does not replace approval/consent:

```bash
# on ocr-prod
python3 /home/rchaykoski/gophish/campaign-preflight-20270102.py \
  --group-id 3 --template-id 3 --page-id 3 --smtp-id 3 \
  --landing-url https://gophish.swocts.com/landing

# lab sink rehearsal only
python3 /home/rchaykoski/gophish/campaign-preflight-20270102.py \
  --group-id 3 --template-id 3 --page-id 3 --smtp-id 1 \
  --landing-url http://172.16.16.41:8080
```

## Threshold and sampling reality check

Rule **52** `gophish-awareness-v2` (control AT-2) is provisional:

- completed campaign; `sent >= 10`; `clickedPct <= 10`; `submittedPct <= 2`;
  `reportedPct >= 20`; campaign age `<= 190` days.

With **10 targets**, each person is 10 percentage points:

- 1 click = 10% (passes only if at most 1 click);
- 1 submission = 10% (**fails** `<= 2%`, so only 0 submissions passes);
- 2 reports = 20% (requires at least 2 human reports).

A synthetic `example.com` cohort or internal SMTP sink cannot honestly produce
human reports; the handoff already states that synthetic/internal-sink
campaigns cannot honestly produce a `>= 20%` human report rate. A rehearsal is
useful for template/link/tracking validation, but it is not AT-2 control
assurance and should not be presented as such.

**Options for the meeting:**

| Option | What it is | Evidence value |
|---|---|---|
| **A. Consented human cohort (recommended for AT-2)** | Approved staff/participant cohort (at least 10, preferably 20–30 for less coarse rates), agreed reporting mechanism and follow-up | Can produce a completed campaign that genuinely tests the control if BRC ratifies thresholds |
| **B. Internal-sink / synthetic rehearsal** | Run KL-SIM 01–05 through profile 1 and the synthetic cohort to validate templates, landing links, tracking and completion | Exercise/lab record only; do not claim rule 52 passed or programme effectiveness |
| **C. BRC revisions** | Split technical simulation hygiene (completed, delivery, no capture, report route tested) from human report-rate measurement; ratify sampling/switching rules | Honest thresholds; avoids forcing a false pass |

Record the chosen option, consent/approval reference, window, template pair,
sending profile, landing URL, domain(s), reporting mechanism and follow-up in
the campaign record below (GoPhish does not store approval metadata).

## Campaign plan template

Fill this in before creating the campaign; keep it with the programme records.

| Field | Value |
|---|---|
| Scenario / campaign name | |
| Objective and control (`AT-2`, framework mapping) | |
| Approval / consent reference and date | |
| Cohort / group ID and size (≥10) | |
| Consent basis / synthetic or human cohort | |
| Template ID + KL-SIM number | |
| Landing page ID (capture flags 0/0) | |
| Sending profile ID and From domain/address | |
| Landing URL / domain(s) | |
| Test window start / `send_by_date` | |
| Reporting mechanism (report address/button) and follow-up | |
| Thresholds agreed for this run | |
| Preflight command + result | |
| Campaign ID after creation / completion date | |
| Evidence collected + Reporting regenerated | |
| Notes / exceptions | |

## Adding more domains

Several domains are available for future scenarios. Keep **admin** and
**landing/sending** roles separate:

- The admin console stays only at `https://gophish.swocts.com` behind Authentik
  (`swocts-awareness-operators` group) and local GoPhish login. Do not expose
  port `3333`, `/api/`, or the admin path on a landing-only domain.
- Use new domains for **landing pages** (and, only if properly authenticated,
  separate **sending** identities). Prefer subdomains; do not repurpose a domain
  with existing mailboxes or a production site without owner approval.
- Only use domains you own or are explicitly authorised to use. Do not use
  third-party lookalike domains without written approval; do not capture real
  credentials; keep all landing pages at `capture_credentials=0` and
  `capture_passwords=0`.
- Keep the admin `/api/` allowlist, GET/HEAD-only proxy guard and Authentik
  group unchanged. Adding a landing domain must not weaken them.

### Per-domain readiness checklist

For each new domain `<domain>` (use a dedicated proxy host or a `/landing`
location matching the existing `gophish.swocts.com` pattern):

1. **Purpose and approval:** record why the domain exists, who owns it, which
   scenario/cohort uses it, and approval for any brand/theme resemblance.
2. **DNS (external and internal):** internal Technitium A record
   `<domain> -> 172.16.16.11` (NPM); external DNS A record to the public endpoint
   if the landing page is external. Follow the existing `gophish.swocts.com`
   pattern (unproxied or Cloudflare DNS-only); make sure a `CAA` record, if one
   exists, permits the certificate authority.
3. **NPM/TLS:** create the NPM proxy host with Let's Encrypt (or an approved
   internal certificate), force SSL and HTTP/2; forward the landing path to the
   GoPhish phish server `http://172.16.16.41:8080` (never to the admin `:3333`
   endpoint). Back up the NPM host JSON before changing it.
4. **Verify landing exposure:** `https://<domain>/landing/?rid=bogus` must reach
   GoPhish (404 for a bogus id) rather than redirect to Authentik or serve the
   admin console. `https://<domain>/` must not expose the admin console.
   `tools/gophish/check_domain.py <domain>` performs the DNS/TLS/landing checks.
5. **If the domain sends mail:** add SPF, DKIM and DMARC records in the domain's
   DNS; start DMARC at `p=none` and tighten only after alignment is verified.
   Create a dedicated GoPhish SMTP profile for the domain; verify the SMTP
   certificate (`ignore_cert_errors=0` for external profiles); test delivery to
   the internal sink/seed first. Keep `swocts.com` primary mail/auth domains out
   of simulation sending unless the email owner approves.
6. **Preflight:** add the domain/landing URL and profile to the preflight run:
   ```bash
   python3 /home/rchaykoski/gophish/campaign-preflight-20270102.py \
     --group-id <id> --template-id <id> --page-id <id> \
     --smtp-id <id> --landing-url https://<domain>/landing
   ```
7. **Record:** add the domain, proxy host, certificate expiry and approval to the
   programme record; re-run `gophish_verify.py`/Reporting checks if the public
   boundary changes.

Domain role table to fill in:

| Domain | Owner/purpose | Role (landing / sending / both) | External DNS | Internal DNS | NPM host / cert expiry | SMTP profile | Approval ref |
|---|---|---|---|---|---|---|---|
| `gophish.swocts.com` (existing) | awareness console + landing | admin console + landing | A to public endpoint (unproxied) | A to `172.16.16.11` | host 67 / Let's Encrypt | 3 external / 1 sink | existing |
| `sim.secure-vault.me` | landing only | landing | A to `70.24.111.92` (DreamHost) | A to `172.16.16.11` | host 86 / cert 124, Let's Encrypt to 2 Apr 2027 | — | 2 Jan 2027 setup |
| `sim.bankingai.cloud` | landing only | landing | A to `70.24.111.92` (DreamHost) | A to `172.16.16.11` (zone `sim.bankingai.cloud`) | host 87 / cert 125, Let's Encrypt to 2 Apr 2027 | — | 2 Jan 2027 setup |

### Candidate domains checked 2 January 2027

Both domains are currently on **DreamHost shared hosting** (`173.236.198.118`,
Apache), not NPM/GoPhish. A `/landing/?rid=preflight` request returns an Apache
404, which is **not** a GoPhish landing endpoint. Neither domain has public MX
or TXT records (no SPF/DKIM/DMARC) at the time of the check.

| Domain | Public DNS | Internal Technitium DNS | TLS | Current HTTPS | Verdict |
|---|---|---|---|---|---|
| `secure-vault.me` | DreamHost NS; A `173.236.198.118` (root and `www`) | **no answer**; an internal zone/delegation shows NS `ns1.rccms.ca`, which does not resolve publicly | valid to 20 Feb 2027 | Apache placeholder page; `/landing/` = Apache 404 (not GoPhish) | Not ready; fix internal DNS/split-horizon; suitable for a landing-only subdomain after NPM setup |
| `bankingai.cloud` | DreamHost NS; A `173.236.198.118`; root 301 → `www.bankingai.cloud` | resolves the same public IP | valid to 2 Mar 2027 | existing site `Home - Bankingai.cloud` on Apache/WordPress; `/landing/` = Apache 404 (not GoPhish) | Existing site; do not repurpose root/`www`; use a dedicated landing subdomain |

**Recommended setup for both:**

- Use a **dedicated subdomain** for GoPhish, for example `sim.secure-vault.me`
  and `sim.bankingai.cloud`. Keep existing `www`/root site content intact and
  keep the admin console only on `https://gophish.swocts.com`.
- External DNS at DreamHost: A record for the landing subdomain to the public
  NPM endpoint (`70.24.111.92`, the same pattern as `gophish.swocts.com`,
  unproxied). Internal Technitium: A record for the subdomain to
  `172.16.16.11` (NPM). First correct the internal `secure-vault.me`
  zone/delegation (`ns1.rccms.ca`) that currently returns no answer.
- On NPM, create a proxy host for the subdomain forwarding to the GoPhish phish
  server `http://172.16.16.41:8080` with Let's Encrypt + force SSL/HTTP2.
  Do not forward it to the admin `:3333` endpoint. Back up the NPM host JSON.
- Verify from a host that can resolve it (or pin the public IP while internal
  DNS is being fixed):

  ```bash
  python3 tools/gophish/check_domain.py sim.secure-vault.me
  python3 tools/gophish/check_domain.py sim.bankingai.cloud
  # before DNS is live, verify the origin IP explicitly:
  python3 tools/gophish/check_domain.py secure-vault.me \
    --address 173.236.198.118
  ```

  The check only passes when the response is GoPhish's plain-text
  `404 page not found` for the bogus `rid`, with a valid certificate and no
  Authentik/login redirect.
- Treat both as **landing-only** until SPF, DKIM and DMARC are configured for
  the chosen subdomain/domain and a dedicated SMTP profile is approved. Do not
  send simulation mail from `swocts.com` primary mail/auth domains or from an
  existing site without the email owner's approval.
- Both names are finance/AI themed; confirm the scenario theme and brand use in
  the approval record and do not impersonate a third-party brand.

### Configured landing subdomains (applied 2 January 2027)

Both dedicated landing subdomains are live and verified; root/`www` sites were
not changed and no GoPhish campaign was launched or sent.

| Item | `sim.secure-vault.me` | `sim.bankingai.cloud` |
|---|---|---|
| External DNS (DreamHost) | A `70.24.111.92` | A `70.24.111.92` |
| Internal DNS (TechDNS1/2) | `sim` A `172.16.16.11` in `secure-vault.me` | zone `sim.bankingai.cloud`, apex A `172.16.16.11` |
| NPM proxy host | **86** → `http://172.16.16.41:8080` | **87** → `http://172.16.16.41:8080` |
| NPM certificate | **124** (Let's Encrypt, expires 2 Apr 2027) | **125** (Let's Encrypt, expires 2 Apr 2027) |
| TLS / redirect | SSL forced, HTTP/2; HTTP 301 → HTTPS | SSL forced, HTTP/2; HTTP 301 → HTTPS |
| Landing URL to use | `https://sim.secure-vault.me/landing` | `https://sim.bankingai.cloud/landing` |
| `check_domain.py` | READY (GoPhish 404 signature PASS) | READY (GoPhish 404 signature PASS) |
| Preflight (all 5 pairs, profile 3) | 3–7 ready, no blockers | 3–7 ready, no blockers |
| Weekly verifier (`gophish_verify.py`) | Included in 11/11 checks, evidence **4145** | Included in 11/11 checks, evidence **4145** |

- **HAProxy SNI allowlist:** added both hosts to `is_public_npm` in
  `/root/ztna-sni/haproxy.cfg` on CT 111; validated with `haproxy -c`, reloaded
  via HUP. Backup:
  `/root/ztna-sni/haproxy.cfg.bak-before-sim-domains-20270102`. Public HTTPS
  SNI validation logs confirm both names reach `npm_internal`.
- **Internal DNS:** added on both TechDNS1 (`172.16.16.36`, OpenBao
  `technitium-admin`) and TechDNS2 (`172.16.16.46`); backup
  `/etc/dns/zones/secure-vault.me.zone.bak-before-sim-domains-20270102` in each
  container. `www.bankingai.cloud`/`bankingai.cloud` still resolve the public
  DreamHost site because the new internal zone is scoped to
  `sim.bankingai.cloud`.
- **Backups / rollback:** NPM hosts+certs before the change:
  `/root/npm-hosts-before-sim-domains-20270102.json` on `pve3`. To roll back,
  disable/delete NPM hosts 86/87 and certs 124/125 through the NPM API, restore
  the HAProxy backup and reload, and remove the internal DNS records/zone.
- **Landing-only boundary:** these domains are for landing pages only. Do not
  point them at the admin console `:3333`; keep the admin console on
  `https://gophish.swocts.com` behind Authentik. No SPF/DKIM/DMARC or SMTP
  profile is configured for them, so do not send from them until separately
  approved and configured.

## Operating sequence after approval

1. Run preflight for the chosen pair/profile; keep the JSON output with the
   approval record.
2. Ensure the cohort is the approved one (synthetic group 3 for rehearsal, or
   the consented human cohort).
3. Create the campaign in the console with an explicit `send_by_date`; keep
   credential capture disabled.
4. Complete the campaign when the window closes; wait for the connector to
   collect the completed aggregate (active campaigns are skipped by default).
5. Run `php artisan opengrc:evidence:validate` / read the AT-2 rule result and
   regenerate Reporting; record whether the result is a real control result or a
   rehearsal.
6. Restore/clean up any test artefacts; keep raw target/timeline data in GoPhish.

## Current gaps to close

- BRC ratification (or revision) of rule 52 thresholds/sampling; choose option A
  or C before claiming AT-2 assurance.
- Consented human cohort and reporting mechanism, or an approved programme
  decision that synthetic rehearsals do not count as human-report assurance.
- New landing subdomains `sim.secure-vault.me` and `sim.bankingai.cloud` are
  configured and verified (NPM hosts 86/87, certs 124/125); no campaign uses
  them yet. SPF/DKIM/DMARC and SMTP profiles for those domains are not set up
  (landing-only).
- `ocr-dev` console remains HTTP (management only), not production.

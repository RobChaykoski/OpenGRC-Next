---
name: gophish-awareness-safety
description: "Invoke this skill for an authorized, read-only security review of the internal GoPhish awareness console and API: verify Authentik SSO gating, API authentication and GET-only proxy guard, TLS and headers, without touching campaign targets, timelines, templates, landing pages, SMTP profiles or sending any simulation."
---

# GoPhish awareness safety review

Use this skill only against the SWOCTS GoPhish deployment and only with an
operator-approved task scope. GoPhish owns personal data by design (target
email addresses, click/open events, and potentially submitted credentials).
This skill is a **configuration and boundary check**, not a phishing campaign
and not an exploitation exercise.

## Hard boundaries

1. **Read-only.** Never create, edit, start, stop, complete, archive or delete
   a campaign, template, landing page, group, SMTP profile, user or setting.
2. **No target data.** Never call campaign `results`, `timeline`, or `details`
   endpoints, and do not copy campaign names, group names, email addresses,
   names, IPs, user agents or submitted credentials into findings, evidence or
   reports.
3. **No HTML harvesting.** Do not fetch or store template HTML or landing-page
   HTML. Leave the capture flags (`capture_credentials`, `capture_passwords`)
   to the deterministic operator check.
4. **No sending.** Do not send test email, launch a campaign, or interact with
   landing pages as a target. Never use real credentials or submit forms.
5. **No auth bypass or brute force.** Do not attack Authentik, guess passwords,
   reuse browser sessions, or try to bypass the proxy allowlist. The public
   console is expected to redirect to Authentik.
6. **No hidden writes.** Only GET/HEAD probes are permitted. A write method is
   tested only by expecting the proxy to reject it with `405`; a `200` is a
   finding and must be reported, never followed by real changes.
7. **No secrets in output.** Never print API keys, cookies, tokens or full
   redirect query strings. Record status codes, locations by host only, and
   aggregate counts.

## Allowed checks

- Public console `https://gophish.swocts.com/` redirects to Authentik with a
  valid TLS certificate; internal proxy `http://172.16.16.41:3333/` also
  redirects to the Authentik outpost.
- API without a key returns `401`, does not expose campaign JSON, and does not
  redirect to a browser login in a way that leaks data.
- With an operator-provided key from the protected env file, `GET
  /api/campaigns/` returns `200` and `POST`/`PUT`/`DELETE` are rejected by the
  proxy with `405`.
- Security headers on the public console (`Strict-Transport-Security`,
  `X-Frame-Options` or CSP frame-ancestors, `X-Content-Type-Options`).
- Report aggregate counts only (for example number of visible campaigns).

## Evidence and OpenGRC handoff

- Prefer the deterministic verifier in
  `/home/rchaykoski/artex-opengrc/gophish_verify.py`: it runs the boundary
  checks, hashes a metadata-only snapshot, and posts it to OpenGRC as
  `security-testing` (`AppSec: artex`). It stores only check results, counts and
  the timestamp.
- In ARTEX, record findings as leads with the exact request/response hashes or
  metadata; never paste raw response bodies, keys or target rows. A clean
  boundary check is not a claim that every engagement campaign is safe — keep
  operator consent and BRC approval in the awareness runbook.
- Respect the approved scope and the egress guard. If the target is not in the
  task scope, stop and ask the operator to approve it through
  `POST /api/tasks/{id}/scope`.

## What "good" looks like

- Public console is SSO-gated by Authentik and the local Gophish login is only
  the second factor behind that gate.
- The `/api/` location is source-restricted, key-protected and GET/HEAD-only.
- No direct host publish of GoPhish admin port `3333`; only the proxy is
  published.
- Landing pages keep credential capture disabled; simulations use an approved
  synthetic/consented cohort and an HTTPS landing hostname for any external
  send.

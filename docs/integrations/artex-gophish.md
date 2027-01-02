# ARTEX, GoPhish and OpenGRC integration

This page covers the safe, metadata-only link between ARTEX, the internal
GoPhish awareness service and OpenGRC. It complements
[`patch-verification.md`](patch-verification.md) (ARTEX → OpenGRC for patch
verification) and [`gophish-awareness.md`](gophish-awareness.md) (GoPhish
campaign aggregates → OpenGRC).

## Components

| Piece | Live location | Purpose |
|---|---|---|
| ARTEX skill `gophish-awareness-safety` | `/home/rchaykoski/artex/skills/gophish-awareness-safety/SKILL.md` | Read-only review boundaries and allowed checks for agents |
| `gophish_verify.py` | `/home/rchaykoski/artex-opengrc/gophish_verify.py` | Deterministic SSO/API/TLS boundary checks and OpenGRC evidence |
| Source copies | `tools/artex-gophish/` in this repository | Reviewed source for the skill and verifier |
| GoPhish campaign connector | OpenGRC evidence source 2 | Aggregate campaign summaries only; see `gophish-awareness.md` |

The ARTEX skill is mounted from `/home/rchaykoski/artex/skills` into the ARTEX
container (`./skills:/app/skills`), so adding it needs no image rebuild.
`gophish_verify.py` imports `artex_verify.py` for the shared OpenBao-scoped
configuration and OpenGRC request helpers.

## Run

```bash
cd /home/rchaykoski/artex-opengrc
python3 gophish_verify.py \
  --gophish-env-file /home/rchaykoski/reporting/.env
```

Preview without posting:

```bash
python3 gophish_verify.py --dry-run
```

The verifier reads `GOPHISH_KEY` only from the protected env file (or the
environment) and never logs it. It posts a `security-testing` evidence snapshot
to OpenGRC under client `artex` (`AppSec: artex`) with stable unit id
`artex-gophish-posture`. Re-running with the same snapshot is idempotent; a
later changed snapshot supersedes the previous one.

## Checks

| Check | Pass condition |
|---|---|
| `public_console_sso` | `https://gophish.swocts.com/` returns a redirect to Authentik and validates TLS |
| `public_security_headers` | HSTS, frame protection (`X-Frame-Options` or CSP `frame-ancestors`) and `X-Content-Type-Options: nosniff` |
| `internal_console_sso` | `http://172.16.16.41:3333/` redirects to the Authentik outpost |
| `api_unauthenticated_rejected` | `GET /api/campaigns/` without a key returns `401` and no campaign JSON |
| `api_campaign_list` | Authenticated `GET /api/campaigns/` returns `200`; only the count is stored |
| `api_methods_read_only` | With the operator key, `POST`/`PUT`/`DELETE /api/campaigns/` all return `405` |
| `api_state_changing_get_blocked` | GoPhish 0.12.1's state-changing `GET /api/campaigns/{id}/complete` returns `405` from the proxy (probed with a non-existent id) |

Skipped checks are recorded explicitly. If the key is unavailable the method
guard is `skipped`, not silently passed.

## Privacy and evidence boundary

The snapshot contains only:

- check ids, `passed`/`failed`/`skipped` and detail text;
- HTTP status codes, redirect hostnames and security-header booleans;
- an aggregate visible-campaign count;
- the schema, target name/host/port, verdict and capture timestamp.

It does **not** contain API keys, cookies, tokens, redirect query strings,
campaign names, group names, target email addresses, names, IPs, timeline
events, submitted credentials, template HTML, landing-page HTML or SMTP
profiles. The script never calls campaign `results`, `timeline` or `details`
endpoints and never starts or sends a simulation.

`security-testing` is accepted by OpenGRC's evidence ingestion API and stored as
append-only, hash-verified evidence with status Unknown; no validation rule
turns this snapshot into a control verdict by itself. Awareness campaign
verdicts still come from the GoPhish campaign aggregates and the BRC-approved
validation rule.

## SSO and API integration

| Surface | Browser | Machine API |
|---|---|---|
| OpenGRC | Native Authentik OIDC (`opengrc.swocts.com`) | Sanctum PAT with client binding and `evidence.write` (`POST /api/v1/evidence`) |
| GoPhish | Authentik forward-auth at `gophish.swocts.com`; local Gophish login behind it | Gophish API key through the source-restricted, GET/HEAD-only proxy `/api/` |
| ARTEX | Authentik forward-auth at `artex.swocts.com`; local ARTEX login behind it | Internal `http://172.16.16.88:8787`, JWT from `POST /api/auth/login`; credentials in OpenBao |
| Reporting | Native Authentik OIDC (`reporting.swocts.com`) | Read-only collectors; no inbound API |

`artex.swocts.com` and `gophish.swocts.com` are behind Authentik's forward-auth
proxy. Machine clients therefore use the internal addresses and keys above;
they are not sent through the browser SSO redirect. OpenBao stores the
verifier password and OpenGRC token in `secret/opengrc/artex-opengrc`; the
verifier reads them with its periodic read-only token in `.openbao-token`.
See `docs/operations/authentik-sso.md`, `docs/operations/gophish-sso.md` and
`docs/operations/api-connectivity.md`.

## Operating rules

- Scope is approved per ARTEX task (`POST /api/tasks/{id}/scope`); the GoPhish
  target is never added globally to the ARTEX egress allowlist.
- The skill and verifier are read-only. Any operator testing beyond these
  checks needs an explicit approved window and must still avoid target rows,
  campaign sends and credential capture.
- Since 2 January 2027 OpenGRC/Reporting use the dedicated non-admin
  `awareness-operator` account's API key; the old reader account was deleted
  and the admin API key was rotated out of connectors. Keep the proxy
  allowlist, GET/HEAD guard and state-changing-GET block in front of `/api/`.

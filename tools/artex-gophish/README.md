# ARTEX ↔ GoPhish ↔ OpenGRC

Safe, metadata-only integration pieces for using the internal GoPhish
deployment as an ARTEX target without touching target data or sending
simulations.

| File | Deployed path | Purpose |
|---|---|---|
| `SKILL.md` | `/home/rchaykoski/artex/skills/gophish-awareness-safety/SKILL.md` | ARTEX skill with read-only boundaries and allowed checks |
| `gophish_verify.py` | `/home/rchaykoski/artex-opengrc/gophish_verify.py` | Deterministic boundary checks and OpenGRC `security-testing` evidence |

## Run the verifier

```bash
cd /home/rchaykoski/artex-opengrc
python3 gophish_verify.py \
  --gophish-env-file /home/rchaykoski/reporting/.env
```

The script reuses the OpenBao-scoped credentials of `artex_verify.py` (env file
plus `.openbao-token`) and reads `GOPHISH_KEY` from the protected Reporting env
file only in memory. It posts to OpenGRC as `security-testing` under
`AppSec: artex` with `external_id=artex-gophish-posture`.

Checks (11): public console SSO redirect and TLS, security headers, TLS and
GoPhish 404-signature checks for the three landing bases
(`gophish.swocts.com`, `sim.secure-vault.me`, `sim.bankingai.cloud`), internal
proxy SSO redirect, unauthenticated API rejection, authenticated aggregate
campaign count, `POST`/`PUT`/`DELETE` returning `405` from the GoPhish proxy,
the GoPhish 0.12.1 state-changing campaign-complete GET returning `405`, and
the non-admin operator key being refused (`403`) on the admin-only users
endpoint. Override the landing probes with repeated `--landing-url` arguments
if the bases change. Evidence is linked to the `gophish` asset and `AT-2`
control.

The evidence contains only check results, HTTP status codes, a campaign count
and a timestamp. No API key, cookie, token, target row, timeline event, template
HTML, landing-page HTML or SMTP profile is read into the snapshot.

It runs weekly on `opengrc-prod` (Sunday 05:20 UTC) via crontab, appending its
metadata-only JSON to mode-600 `~/artex-opengrc/gophish_verify.log`. Crontab
backup before adding the job: `~/crontab.bak-before-gophish-verify-20270102`.

## Bounded ARTEX task template

For a deeper, operator-approved review using the `gophish-awareness-safety`
skill, use `artex_gophish_task.py` (source in `tools/artex-gophish/`, deployed
to `/home/rchaykoski/artex-opengrc/`). It creates the task, approves the target
hostname **and any private IP it resolves to for that task only** (ARTEX's
sandbox otherwise refuses private addresses such as the NPM hop), and waits
without posting OpenGRC evidence:

```bash
cd /home/rchaykoski/artex-opengrc
python3 artex_gophish_task.py --dry-run
python3 artex_gophish_task.py --max-wait 1200
```

`--create-only` creates the task and scopes without waiting. Do not add the
target or private IP globally to the ARTEX egress allowlist. A dry run resolves
`gophish.swocts.com` and prints the private scope IPs (currently
`172.16.16.11`) without creating anything.

## SSO and API paths

- Browser SSO: `https://artex.swocts.com` and `https://gophish.swocts.com`
  both sit behind Authentik (forward-auth proxy). OpenGRC uses native OIDC.
- ARTEX API: internal `http://172.16.16.88:8787`, JWT from
  `POST /api/auth/login`; credentials come from OpenBao.
- GoPhish API: internal `http://172.16.16.41:3333/api/` through the proxy,
  source allowlisted, key-authenticated and GET/HEAD-only.
- OpenGRC evidence API: `POST /api/v1/evidence` with a client-bound Sanctum
  token (`evidence.write`).

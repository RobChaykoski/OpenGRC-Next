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

Checks: public console SSO redirect and TLS, security headers, internal proxy
SSO redirect, unauthenticated API rejection, authenticated aggregate campaign
count, `POST`/`PUT`/`DELETE` returning `405` from the GoPhish proxy, and the
GoPhish 0.12.1 state-changing campaign-complete GET returning `405`.

The evidence contains only check results, HTTP status codes, a campaign count
and a timestamp. No API key, cookie, token, target row, timeline event, template
HTML, landing-page HTML or SMTP profile is read into the snapshot.

## SSO and API paths

- Browser SSO: `https://artex.swocts.com` and `https://gophish.swocts.com`
  both sit behind Authentik (forward-auth proxy). OpenGRC uses native OIDC.
- ARTEX API: internal `http://172.16.16.88:8787`, JWT from
  `POST /api/auth/login`; credentials come from OpenBao.
- GoPhish API: internal `http://172.16.16.41:3333/api/` through the proxy,
  source allowlisted, key-authenticated and GET/HEAD-only.
- OpenGRC evidence API: `POST /api/v1/evidence` with a client-bound Sanctum
  token (`evidence.write`).

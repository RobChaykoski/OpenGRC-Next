# Gophish behind Authentik

Both GoPhish instances are fronted by an internal Nginx container that gates the
operator console with Authentik's embedded proxy outpost. Gophish itself is not
published on the admin port; only the proxy publishes the admin URL.

## Instances

| Host | Admin URL | Landing pages | Authentik | Allowed group |
|---|---|---|---|---|
| `ocr-prod` (172.16.16.41) | `http://172.16.16.41:3333` | `http://172.16.16.41:8080` | `https://auth.swocts.com` (172.16.16.41:9000) | `swocts-platform-admins` |
| `ocr-dev` (172.16.16.44) | `http://172.16.16.44:3334` | `http://172.16.16.44:8081` | `http://172.16.16.44:9000` (ecosystem-test) | `gophish-operators` (contains `akadmin` and `instructor01`) |

Both the forward-auth proxy provider and the Authentik application are named
`Gophish` (`slug=gophish`, `forward_single` mode). The provider is attached to
the embedded outpost, and the application has a group policy binding so only
the listed group can complete authorization. On `ocr-prod`, the break-glass
`akadmin` account was added to `swocts-platform-admins` so it is not locked out
by the group binding.

## Compose shape

`~/gophish/docker-compose.yml` on each host runs two containers:

- `gophish` (`gophish/gophish:0.12.1`) with only the landing-page port published
  (`8080` on ocr-prod, `8081` on ocr-dev) and admin `3333` exposed on the
  Compose network only.
- `gophish-proxy` (`nginx:1.27-alpine`) publishing the admin port
  (`3333` on ocr-prod, `3334` on ocr-dev) and proxying `/` to `gophish:3333`.

The proxy config is `~/gophish/proxy/nginx.conf` on each host. It:

- sends every browser request through Nginx `auth_request` to the embedded
  outpost's `/outpost.goauthentik.io/auth/nginx`;
- redirects unauthenticated requests to `/outpost.goauthentik.io/start`;
- proxies `/outpost.goauthentik.io/` to the Authentik server so login and
  callback complete on the same host;
- forwards Authentik identity headers to Gophish and sets `absolute_redirect
  off` so redirects stay on the external `host:port`;
- allows `/api/` to bypass the interactive Authentik login only from the
  OpenGRC host (`172.16.16.88`), the local lab-status monitor
  (`172.16.16.96`) and localhost, while Gophish still enforces its API key.

On ocr-dev, the ecosystem-test Authentik stack sets
`AUTHENTIK_HOST` / `AUTHENTIK_HOST_BROWSER` to `http://172.16.16.44:9000` and
the embedded outpost config matches that URL so the browser redirect works from
another machine.

## Connector isolation and credentials

- OpenGRC source 2 (`GoPhish (production)`) uses a dedicated Gophish user
  `opengrc-reader` (role `user`) API key, not the Gophish admin key. The key is
  stored encrypted in the OpenGRC evidence source.
- The primary Gophish admin password and admin API key were rotated on
  2026-12-27; the new admin password is in `~/gophish/admin-password.txt`
  (mode 600) on `ocr-prod`. The reader password is in
  `~/gophish/reader-password.txt` (mode 600).
- The ocr-dev admin password and API key were rotated on 2026-12-27; the new
  password is in `~/gophish/admin-password.txt` on `ocr-dev`.

## Verification

- Unauthenticated browser hit to the admin URL returns `302` to the Authentik
  login flow; following it reaches the Authentik login page.
- An Authentik user in the allowed group completes login and lands on
  `Gophish - Login`; a user outside the group gets `Permission denied - …`.
- From the OpenGRC host, `/api/campaigns/` reaches Gophish and returns `401`
  without the API key; `opengrc:evidence:collect --source=2 --dry-run` reads the
  source normally.
- `docker compose ps` shows no host `3333`/`3334` mapping on the `gophish`
  container itself.

## Remaining edge

- The admin URLs are still HTTP on the management network. Moving to HTTPS
  needs a proxy-host entry and certificate in Nginx Proxy Manager on
  `172.16.16.11` (no credentials were available from this host) or another
  reverse proxy; when that is added, update the Authentik provider
  `external_host`, the Nginx config external host headers, and the OpenGRC
  source base URL if it changes.

## Rollback

Each host has the previous Compose file next to the current one as
`docker-compose.yml.bak-gophish-sso-*`. To restore direct HTTP access, put the
backup back, `docker compose up -d`, and remove or disable the Authentik
provider/application if no other host uses it. The Authentik database backup
from before the ocr-prod change is
`~/authentik/authentik-db-before-gophish-proxy-20261227.sql`.

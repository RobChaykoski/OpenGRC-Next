# Gophish behind Authentik

Both GoPhish instances are fronted by an internal Nginx container that gates the
operator console with Authentik's embedded proxy outpost. Gophish itself is not
published on the admin port; only the proxy publishes the admin URL. Production
is additionally fronted by Nginx Proxy Manager (NPM) for TLS at
`https://gophish.swocts.com`.

## Instances

| Host | Admin URL | Landing pages | Authentik | Allowed group |
|---|---|---|---|---|
| `ocr-prod` (172.16.16.41) | `https://gophish.swocts.com` (NPM → `172.16.16.41:3333`) | `http://172.16.16.41:8080`; also `https://sim.secure-vault.me/landing` and `https://sim.bankingai.cloud/landing` (NPM hosts 86/87 → `:8080`) | `https://auth.swocts.com` (172.16.16.41:9000) | `swocts-awareness-operators` |
| `ocr-dev` (172.16.16.44) | `http://172.16.16.44:3334` | `http://172.16.16.44:8081` | `http://172.16.16.44:9000` (ecosystem-test) | `gophish-operators` (contains `akadmin` and `instructor01`) |

The old production address `http://172.16.16.41:3333` now redirects browser
requests to `https://gophish.swocts.com/`. The `/api/` location on the internal
address is unchanged so OpenGRC evidence collection does not depend on the
public hostname.

Both the forward-auth proxy provider and the Authentik application are named
`Gophish` (`slug=gophish`, `forward_single` mode). The provider is attached to
the embedded outpost, and the application has a group policy binding so only
the listed group can complete authorization. On 2 January 2027 the binding was
narrowed from `swocts-platform-admins` to the dedicated
`swocts-awareness-operators` group (contains `swocts` and break-glass
`akadmin`); Authentik backup before the change:
`~/authentik/scheduled/authentik-db-20270102-015516.sql.gz`. ARTEX uses its
own Authentik proxy provider 26 with the LAN/ZTNA policy binding.

## Compose shape

`~/gophish/docker-compose.yml` on each host runs two containers:

- `gophish` (`gophish/gophish:0.12.1`) with only the landing-page port published
  (`8080` on ocr-prod, `8081` on ocr-dev) and admin `3333` exposed on the
  Compose network only. Verified on 28 December 2026 that `0.12.1` is still the
  latest upstream release and its digest matches the Docker Hub `latest` tag
  (`sha256:8a57cd171999dcd1fa33f346d6898440913ae14be114ffc850cc678354672d29`);
  there is no newer official Gophish image to upgrade to.
- `gophish-proxy` (`nginx:1.30.9-alpine`, updated from EOL `1.27-alpine` on
  28 December 2026) publishing the admin port (`3333` on ocr-prod, `3334` on
  ocr-dev) and proxying `/` to `gophish:3333`.

The proxy config is `~/gophish/proxy/nginx.conf` on each host. It:

- sends every browser request through Nginx `auth_request` to the embedded
  outpost's `/outpost.goauthentik.io/auth/nginx`;
- redirects unauthenticated requests to `/outpost.goauthentik.io/start`;
- proxies `/outpost.goauthentik.io/` to the Authentik server so login and
  callback complete on the same host;
- forwards Authentik identity headers to Gophish and sets `absolute_redirect
  off` so redirects stay on the canonical hostname;
- redirects non-canonical browser hosts (including the old internal
  `172.16.16.41:3333` address) to `https://gophish.swocts.com/`;
- sends the canonical HTTPS host/proto to Authentik and Gophish so the
  provider `external_host` and redirect URIs match;
- allows `/api/` to bypass the interactive Authentik login only from the
  OpenGRC host (`172.16.16.88`), the local lab-status monitor
  (`172.16.16.96`) and localhost, while Gophish still enforces its API key.
- since 2 January 2027 returns `405` for `/api/` methods other than
  `GET`/`HEAD`, and adds HSTS, `X-Frame-Options: SAMEORIGIN`,
  `X-Content-Type-Options: nosniff`, `Referrer-Policy` and
  `Content-Security-Policy: frame-ancestors 'self'` to browser responses
  (backup `~/gophish/proxy/nginx.conf.bak-before-security-headers-20270102`).

Production TLS is terminated by Nginx Proxy Manager on `172.16.16.11`:

- NPM proxy host 67 (`gophish.swocts.com`, HTTP → `172.16.16.41:3333`,
  certificate 113 from Let's Encrypt, force SSL, HTTP/2). On 2 January 2027 a
  custom location `^~ /landing` was added on host 67 forwarding directly to the
  GoPhish phish server `http://172.16.16.41:8080`, providing the HTTPS landing
  base URL `https://gophish.swocts.com/landing` without a new hostname or
  certificate. The admin `/` path remains Authentik forward-auth plus local
  GoPhish login; `/api/` remains internal allowlisted (NPM external `/api/` is
  not used by connectors). Host 67 backup:
  `/root/npm-host-67-before-gophish-landing-20270102.json` on `pve3`; verified
  `https://gophish.swocts.com/landing/?rid=bogus` reaches GoPhish (404) rather
  than Authentik, while `/` still returns the Authentik 302.
- Cloudflare DNS A record `gophish.swocts.com → 70.24.111.92` (unproxied).
- Internal Technitium DNS (TechDNS1 `172.16.16.36` and TechDNS2
  `172.16.16.46`) A records `gophish.swocts.com → 172.16.16.11`.
- Authentik provider `Gophish` `external_host` and its OAuth2 redirect URIs
  are `https://gophish.swocts.com` (the previous `http://172.16.16.41:3333`
  callback URLs were replaced, otherwise Authentik returns
  `redirect_uri_no_match`).

On ocr-dev, the ecosystem-test Authentik stack sets
`AUTHENTIK_HOST` / `AUTHENTIK_HOST_BROWSER` to `http://172.16.16.44:9000` and
the embedded outpost config matches that URL so the browser redirect works from
another machine.

## Connector isolation and credentials

- Since 2 January 2027 OpenGRC source 2 (`GoPhish (production)`) and Reporting
  use the API key of the dedicated non-admin operator account
  `awareness-operator` (role `User`, id 3). That account owns all 2 campaigns,
  3 groups, 7 pages, 7 templates, 2 SMTP profiles and 2 results, so a
  non-admin key now sees every awareness object. The key is in OpenBao
  `openbao://secret/opengrc/gophish-api` and Reporting `.env` `GOPHISH_KEY`
  (backup `.env.bak-before-operator-key-20270102`). The old `opengrc-reader`
  account was deleted (old key 401). The migration is reproducible with
  `tools/gophish/migrate_operator.py` and backup
  `~/gophish/data/gophish.db.bak-before-operator-migration-20270102`; see
  `docs/integrations/gophish-awareness.md` section 2a.
- Compensating controls: the proxy `/api/` location allows only
  `172.16.16.88`/`172.16.16.96`/loopback/local Docker gateway, requires the
  API key, allows only `GET`/`HEAD` (`POST`/`PUT`/`DELETE` return `405`), and
  blocks GoPhish 0.12.1's state-changing `GET /api/campaigns/{id}/complete`
  with `405` (backups `~/gophish/proxy/nginx.conf.bak-before-api-get-only-20270102`
  and `...bak-before-block-complete-get-20270102`).
- The `admin` account remains break-glass. Its API key was rotated on
  2 January 2027 and stored mode-600 at `~/gophish/admin-api-key.txt` on
  `ocr-prod`; connectors and Reporting do not use it. The admin password is in
  `~/gophish/admin-password.txt` (mode 600). On 28 December 2026 the admin
  password file was verified against the stored bcrypt hash for the `admin`
  user; the Authentik user `swocts` (`rob@swocts.com`) is a member of the
  allowed `swocts-awareness-operators` group. Sign in to
  `https://gophish.swocts.com` with Authentik, then use the local Gophish
  `admin` credentials from that file. The operator password is in
  `~/gophish/awareness-operator-password.txt` (mode 600).
- Campaign 4 was renamed on 2 January 2027 to remove an email address from the
  campaign name; the DreamHost SMTP profile (`id=3`) now has
  `ignore_cert_errors=0` after verifying `smtp.dreamhost.com:587` presents a
  valid Sectigo chain (`Verify return code: 0 (ok)`). The internal SMTP sink
  (`id=1`) remains a local test target.
- The ocr-dev admin password and API key were rotated on 2026-12-27; the new
  password is in `~/gophish/admin-password.txt` on `ocr-dev`.

## Verification

- Unauthenticated browser hit to `https://gophish.swocts.com/` returns `302` to
  `/outpost.goauthentik.io/start?rd=https://gophish.swocts.com/`, which in turn
  redirects to `https://auth.swocts.com/application/o/authorize/...`; following
  it reaches the Authentik login page.
- The NPM endpoint presents a Let's Encrypt certificate for
  `gophish.swocts.com` (valid 2026-12-27 to 2027-03-27) and HTTP redirects to
  HTTPS.
- An Authentik user in the allowed group completes login and lands on
  `Gophish - Login`; a user outside the group gets `Permission denied - …`.
- From the OpenGRC host, `/api/campaigns/` reaches Gophish on
  `172.16.16.41:3333`, returns `401` without a key, `200` with the operator
  key, and `405` for `POST`/`PUT`/`DELETE` and for
  `GET /api/campaigns/{id}/complete`; `opengrc:evidence:collect --source=2
  --dry-run` reads 2 campaigns normally and Reporting collects 2.
- `gophish_verify.py` reports 11/11 checks passed (8 boundary + 3 landing
  bases including both sim subdomains) and records metadata-only
  `security-testing` evidence in OpenGRC linked to asset `gophish` and control
  `AT-2` (latest evidence **4145**, 2 January 2027); the `gophish-posture`
  rule is Effective. Weekly crontab on `opengrc-prod` (Sunday 05:20 UTC) runs
  the verifier.
- NPM cleanup (2 January 2027): expired, unused certificate **62**
  (`www.swocts.com`, 2026-02-06) had been failing its hourly renewal because
  its `/etc/letsencrypt` renewal file was missing. It was detached from the
  disabled legacy host **45** (`swocts.com`, `www.swocts.com`) and deleted;
  backup `/root/npm-cert62-before-cleanup-20270102.json` on `pve3`. Host 45
  remains disabled with `ssl_forced=false`.
- `docker compose ps` shows no host `3333`/`3334` mapping on the `gophish`
  container itself.

## Remaining edge

- The `ocr-dev` console (`http://172.16.16.44:3334`) is still HTTP on the
  management network. It can be given the same NPM/DNS treatment when needed.
- The production Authentik provider still uses the same forward-auth provider
  and group policy; re-check the allowed group and MFA policy whenever admins
  change.

## Rollback

Each host has the previous Compose file next to the current one as
`docker-compose.yml.bak-gophish-sso-*`; `~/gophish/proxy/nginx.conf.bak-https-*`
on `ocr-prod` is the previous HTTP-only proxy config. To restore direct HTTP
access, put the backups back, `docker compose up -d`, and remove or disable the
Authentik provider/application if no other host uses it. The Authentik database
backup from before the ocr-prod change is
`~/authentik/authentik-db-before-gophish-proxy-20261227.sql`.

To remove the public TLS entry point, delete NPM proxy host 67 (or disable it),
remove the `gophish.swocts.com` Cloudflare/Technitium A records, and revert the
Authentik provider `external_host` to `http://172.16.16.41:3333`.

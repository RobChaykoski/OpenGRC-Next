# Authentik single sign-on rollout

Authentik (`2026.8.5`, `ocr-prod` / `172.16.16.41:9000`, public hosts
`auth.swocts.com` and `authentik.swocts.com`) is the IdP for the SWOCTS estate.
Applications use either native OIDC, a proxy provider through the embedded
outpost, or a machine/API path that intentionally stays outside browser SSO.

## Current coverage (29 December 2026)

| NPM host(s) | Application | Authentik integration | Status |
|---|---|---|---|
| `vault.swocts.com` | Vaultwarden | OAuth2/OIDC provider 19 | done |
| `git.swocts.com` | Forgejo | OAuth2/OIDC provider 5 | done |
| `opengrc.swocts.com` | OpenGRC | OAuth2/OIDC provider 3 | done |
| `patchmon.swocts.com` | PatchMon | OAuth2/OIDC provider 13 (grant types fixed 29 Dec) | done |
| `scanopy.swocts.com` | Scanopy | OAuth2/OIDC provider 6 | done |
| `reporting.swocts.com` | Koski Labs Reporting | OAuth2/OIDC provider 9 | done |
| `ocr.swocts.com`, `health.swocts.com` | OpenCyberRange / OCR Health | OAuth2/OIDC providers 1, 2 | done |
| `artifact-keeper`, `home-assistant` | Artifact Keeper, Home Assistant | OAuth2/OIDC providers 4, 10 | done |
| `homepage.swocts.com` | Homepage | proxy provider 14 | done |
| `nginx-proxy-manager.swocts.com` | Nginx Proxy Manager | proxy provider 16 | done |
| `opnsense.swocts.com` | OPNsense | proxy provider 17 | done |
| `wazuh.swocts.com`, `wazuh-ui.swocts.com` | Wazuh UI | proxy providers 18, 15 | done |
| `gophish.swocts.com` | Gophish | proxy provider 7 (forward-auth nginx) | done |
| `artex.swocts.com` | ARTEX | Authentik forward-auth proxy at NPM (verified 2 Jan 2027) | done |
| `nextcloud.swocts.com` | Nextcloud | OAuth2/OIDC provider 22 + `user_oidc` 8.13.0 | done 29 Dec |
| `immich.swocts.com` | Immich 2.5.5 | OAuth2/OIDC provider 21 + Immich system config | done 29 Dec |
| `authentik.swocts.com`, `auth.swocts.com` | Authentik itself | IdP | n/a |

### Nextcloud

- Installed `user_oidc` 8.13.0 via `occ app:install user_oidc` on VM `1010`
  (`172.16.16.10`).
- Configured provider `Authentik` (id 1):
  - discovery: `https://auth.swocts.com/application/o/nextcloud/.well-known/openid-configuration`
  - UID claim: `nextcloud_uid`; email `email`; display name `name`; `unique-uid=0`
  - `allow_local_remote_servers=true` is required because the IdP resolves to
    the internal NPM address `172.16.16.11`.
- Authentik provider 22 redirect URIs include both
  `https://nextcloud.swocts.com/apps/user_oidc/code` and
  `https://nextcloud.swocts.com/index.php/apps/user_oidc/code` (Nextcloud uses
  the `index.php` form).
- A provider scope mapping `Nextcloud UID Scope` maps Authentik
  `rob@swocts.com` to existing Nextcloud admin `rchaykoski` and other users to
  their Authentik username, so files/admin remain attached to the existing
  account.
- The login page exposes `Login with Authentik` through Nextcloud's
  `alternativeLogins` initial state; the provider login route redirects to
  Authentik and Authentik accepts the callback.

### Immich

- Immich `2.5.5` does **not** support `IMMICH_CONFIG_*` environment overrides;
  OAuth settings live in the `system-config` row of `system_metadata` in the
  Immich PostgreSQL database. Env lines were removed from
  `/root/immich-app/.env`; the DB row was updated under backup
  `/root/immich-app/system-config-before-oidc-20261229.json`.
- Current OAuth settings: enabled, issuer `https://auth.swocts.com/application/o/immich/`,
  client `5ngJO0BQE7zr7VkCyKz8JFTgXClmvXbSckxSr44w` (secret in OpenBao),
  `autoLaunch=true`, `autoRegister=true`, `passwordLogin.enabled=false`
  (preserved from the pre-existing config), `defaultStorageQuota=10`.
  Existing local users are linked by email on first OAuth login; new users
  auto-register.
- Authentik provider 21 redirect URIs:
  `https://immich.swocts.com/auth/login`,
  `https://immich.swocts.com/user-settings`,
  `https://immich.swocts.com/api/oauth/mobile-redirect`,
  `app.immich:///oauth-callback`.
- HTTPS: issued Let's Encrypt certificate `immich.swocts.com` on the
  OpenMetadata VM (`/etc/letsencrypt/live/immich.swocts.com/`), uploaded to NPM
  as certificate **119**, and set NPM host 32 to `ssl_forced=true`,
  `certificate_id=119`. HTTP redirects to HTTPS and the chain verifies.
  Certbot renews on the OpenMetadata VM; `/etc/letsencrypt/renewal-hooks/deploy/npm-cert-sync.py`
  uploads renewed certificates to NPM (ids 117 and 119) and reloads NPM nginx
  (see [npm-cert-sync/](npm-cert-sync/README.md)).

### Credentials and register

- OpenBao: `secret/opengrc/nextcloud-oidc` and `secret/opengrc/immich-oidc`
  hold `client_id`, `client_secret`, `issuer_url`, `provider_pk`,
  `redirect_uris`.
- OpenGRC non-human identities 16 (`Nextcloud OIDC client (Authentik)`) and 17
  (`Immich OIDC client (Authentik)`), 365-day rotation, owner
  `rob@swocts.com`.

### Grant-type fix

PatchMon provider 13 had empty `grant_types`, which causes Authentik to reject
authorize requests with `invalid_request` / `Invalid grant_type for provider`.
The new Immich and Nextcloud providers were also created without grant types
by the API; all three were patched to
`["authorization_code", "refresh_token"]`. Verified Authentik authorize returns
the login flow (`200`) for providers 13, 21 and 22.

## Local-LAN sign-in and notification step-up (1 January 2027)

The default authentication flow's authenticator validation stage no longer
requires the authenticator for the allowlisted operator accounts
(`rob@swocts.com`, `admin@swocts.com`) when the pending user comes only from
the trusted local LAN (`172.16.16.0/24`, loopback, or the local proxy/
container hop) and there have been fewer than 3 recent failed logins for the
account (or 5 for the client IP) in 10 minutes. Any external hop, spoofed
`X-Forwarded-For`/`X-Real-IP`, or recent failure burst still runs the
validation stage; the stage now accepts the **email OTP** device class and
sends the code through the local SMTP-to-ntfy relay to the existing SWOCTS
notification topic. TOTP remains in the database as a rollback but is not in
the current stage class list. OpenGRC's own Breezy challenge has the matching
local-LAN exemption and notification-code step-up; see ADR 0082.

Operational notes:

- Relay on `opengrc-prod`: `/home/rchaykoski/auth-email-relay/` (container
  `swocts-auth-email-relay`, listens on `0.0.0.0:2526`, peer allowlist
  `172.16.16.41,172.16.16.88,127.0.0.1,::1`, reads the write-only ntfy
  publisher token read-only). It never logs message bodies, codes or tokens.
- Authentik backup before the change:
  `~/authentik/authentik-db-before-lan-mfa-20270101.sql.gz`; old policy
  expression saved as
  `~/authentik/mfa-policy-before-lan-bypass-20270101.py`.
- Email OTP stage: `SWOCTS Notify Email OTP` -> `172.16.16.88:2526`;
  `EmailDevice` records for `swocts` and `akadmin`.
- OpenGRC environment: `AUTH_TRUSTED_LAN_*`, `AUTH_RISK_*`,
  `AUTH_NOTIFY_URL=http://172.16.16.88:2586`,
  `AUTH_NOTIFY_TOPIC=koski-alerts`, `AUTH_NOTIFY_TOKEN` from the mode-600
  deployment `.env` (never committed).
- On CT 111, `opengrc.swocts.com` is bound to sentinel-edge
  (`127.0.0.1:8447`, HAProxy PROXY v1) and HAProxy routes its SNI to that
  backend, so NPM and OpenGRC see the real client address (verified NPM log
  `Client 172.16.16.29`) and inbound forwarding headers are stripped.
  Backups: `/root/ztna-sni/haproxy.cfg.bak-before-opengrc-sentinel-20270101`,
  `/etc/sentinel-edge/sentinel-edge.env.bak-before-opengrc-20270101`,
  `/usr/local/sbin/sync-sentinel-certs.sh.bak-before-opengrc-20270101`;
  `sync-sentinel-certs.sh` now syncs the `npm-117` SAN cert for
  `opengrc.swocts.com` on the existing timer.

## Remaining NPM hosts (not migrated)

- **Media on NAS `172.16.16.8`**: `jellyfin.swocts.com`,
  `kavita.swocts.com`, `audiobook.swocts.com`, `photos.swocts.com` (PhotoPrism).
  Need admin access to the NAS/apps and app-native OIDC support where available
  (Jellyfin SSO plugin, Kavita OIDC, Audiobookshelf OIDC, PhotoPrism OIDC);
  do not put mobile-client hosts behind a blanket proxy without checking sync
  clients.
- **Other apps**: `moodle.swocts.com` (no `auth_oidc` plugin installed),
  `ctfd.swocts.com` (no OIDC plugin), `testai.swocts.com` (DNS not resolving
  from pve3; target `172.16.16.32:8080`), `ldap.swocts.com` (LDAP protocol, not
  browser SSO).
- **Excluded**: `longbox.swocts.com`, `uap.swocts.com` (Parallax), external
  `eoc.swocts.com` / `nfp.anotforprofit.com`, disabled `swocts.com`.
- **Machine/API paths that stay outside SSO**: `wazuh-api.swocts.com`,
  `homepage-api.swocts.com`, `opnsense-api.swocts.com` (scoped tokens/API
  keys).
- CTs with no current NPM host: Trilium (CT134), InvoiceNinja (CT200), CTFd
  (CT177), DrawIO (CT121), TammyBot (CT114).

## Rollback

- Authentik DB backup before this change:
  `~/authentik/authentik-db-before-immich-nextcloud-20261229.sql.gz` on
  `ocr-prod`.
- Nextcloud VM backups:
  `/root/nextcloud-config-before-oidc-20261229.php` and
  `/root/nextcloud-db-before-oidc-20261229.sql.gz`; rollback provider config
  with `occ user_oidc:provider` or disable/remove the app.
- Immich: `system-config-before-oidc-20261229.json`,
  `.env.bak-before-oidc-20261229`, `docker-compose.yml.bak-before-oidc-20261229`
  in `/root/immich-app`; restore the `system-config` JSONB row and recreate
  `immich-server`.
- NPM host 32 snapshot:
  `/root/npm-host-32-before-immich-ssl-20261229.json` on `pve3`; certificate 119
  can be removed after reverting host 32 to certificate 0 / ssl false.
- Authentik providers 21/22 and scope mapping `Nextcloud UID Scope` can be
  deleted through the API if reverting fully.

## GoPhish/ARTEX operator scoping (2 January 2027)

Created Authentik group `swocts-awareness-operators` (contains `swocts` and
break-glass `akadmin`) and rebound the `Gophish` application group policy from
`swocts-platform-admins` to it; ARTEX uses proxy provider 26 with the LAN/ZTNA
policy binding. Authentik backup before the change:
`~/authentik/scheduled/authentik-db-20270102-015516.sql.gz`. Unauthenticated
`https://gophish.swocts.com/` and `https://artex.swocts.com/` still redirect to
Authentik after the change.

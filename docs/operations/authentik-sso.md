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
| `fleet.swocts.com` | Fleet | SAML provider 20 | done |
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

### Fleet SAML binding

Fleet's ACS endpoint (`https://fleet.swocts.com/api/v1/fleet/sso/callback`) only
accepts HTTP-POST. Authentik SAML provider **20** must therefore use
`sp_binding = post`; with `sp_binding = redirect` Authentik sends the response
back by GET and Fleet returns **405 Method Not Allowed**, leaving the login
stuck after Authentik authentication.

Fixed 30 December 2026: provider 20 changed from `redirect` to `post`; the
pre-change provider row is saved at
`~/authentik/saml-provider-20-before-post-20261230.txt` on `ocr-prod`. Fleet
user `rob@swocts.com` is SSO-enabled and maps by email (`request.user.email`);
use the Authentik login button rather than a local password. If SSO ever
regresses, verify `sp_binding` first and check the callback route accepts POST:

```bash
docker exec -i authentik-postgresql-1 sh -c \
  "psql -U authentik -d authentik -c \"SELECT provider_ptr_id, sp_binding, acs_url FROM authentik_providers_saml_samlprovider WHERE provider_ptr_id=20;\""
```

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

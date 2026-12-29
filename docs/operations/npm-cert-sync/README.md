# NPM certificate sync deploy hook

Reference copies of the certbot deploy hook that syncs the shared SWOCTS
certificates from the OpenMetadata VM (`172.16.16.89`) to Nginx Proxy Manager
(`172.16.16.11`, CT111).

## Why

Two Let's Encrypt certificates on the OpenMetadata VM are also served by NPM as
uploaded custom certificates:

| Certbot lineage on the OpenMetadata VM | NPM certificate | NPM hosts |
|---|---|---|
| `swocts-internal-20261228` | id 117, `provider=other` | 13 hosts (OpenGRC, Authentik, NPM, OPNsense, PatchMon, Reporting, Scanopy, Wazuh, Homepage API) |
| `immich.swocts.com` | id 119, `provider=other` | host 32 (`immich.swocts.com`) |

Certbot renews both certificates on the OpenMetadata VM, but NPM has copies of
the PEM files that are only updated when someone uploads them. Before the hook,
every renewal needed a manual upload to avoid serving the old certificate
after expiry. NPM's certificate upload endpoint writes the new files but does
not reload nginx, so the hook also re-applies one enabled proxy host that uses
the certificate, which makes NPM regenerate its config and reload nginx.

## Deployed files

On the OpenMetadata VM:

- `/etc/letsencrypt/renewal-hooks/deploy/npm-cert-sync.py` (root, mode 755) —
  copy of [`npm-cert-sync.py`](npm-cert-sync.py).
- `/etc/letsencrypt/npm-sync.json` (root, mode 600) — NPM API endpoint and
  automation credentials, copied from OpenBao `secret/opengrc/npm-automation`
  (`base_url`, `username`, `password`). The hook refuses to run if the file is
  readable by group/other or not owned by root. Values are never printed.
- Existing `/etc/letsencrypt/renewal-hooks/deploy/reload-nginx.sh` is unchanged
  and still reloads the VM's own nginx.

`openmetadata.swocts.com` is served directly by the VM's nginx and is not an NPM
certificate, so the hook prints a skip line for that lineage.

## Behaviour

Certbot runs all executable files in `renewal-hooks/deploy/` after a successful
renewal, with `RENEWED_LINEAGE=/etc/letsencrypt/live/<lineage>`. The hook:

1. exits 0 without touching NPM if the lineage is not in its allowlist;
2. logs in to NPM at `http://172.16.16.11:81` with the automation account;
3. finds the NPM certificate whose `nice_name` matches the lineage;
4. uploads the renewed `fullchain.pem` and `privkey.pem` as a multipart
   `certificate` / `certificate_key` form to
   `/api/nginx/certificates/<id>/upload`;
5. picks the lowest-id enabled proxy host using that certificate and sends
   `PUT /api/nginx/proxy-hosts/<host_id>` with `{"enabled": true}` to trigger
   NPM's config regeneration and nginx reload;
6. prints the certificate id, `expires_on` and host id, or a non-secret HTTP
   status on failure.

`certbot renew --dry-run` does not execute deploy hooks unless
`--run-deploy-hooks` is passed, so a dry run cannot upload staging
certificates.

## Verification (29 December 2026)

- Ran the hook manually for `immich.swocts.com` and
  `swocts-internal-20261228` (RENEWED_LINEAGE set); NPM logs showed
  `Writing Custom Certificate` followed by `Reloading Nginx` for each.
- `openssl s_client -servername` against `172.16.16.11:443` serials match the
  OpenMetadata VM certificate files for `immich.swocts.com` and
  `opengrc.swocts.com`; `https://immich.swocts.com/api/server/ping` returned
  `200` and `https://opengrc.swocts.com/login` returned `302`, both with TLS
  verification `0`.
- Running with `RENEWED_LINEAGE=/etc/letsencrypt/live/openmetadata.swocts.com`
  printed the skip line and exited 0.
- `certbot renew --dry-run` on 29 December 2026 succeeded for all three
  lineages (`immich.swocts.com`, `openmetadata.swocts.com`,
  `swocts-internal-20261228`); deploy hooks are not run during dry runs.

## Rollback

Remove `/etc/letsencrypt/renewal-hooks/deploy/npm-cert-sync.py` and
`/etc/letsencrypt/npm-sync.json`. NPM certificate ids 117 and 119 keep the
certificates last uploaded; renewals then require the previous manual upload
until a hook is restored.

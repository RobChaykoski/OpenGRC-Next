# Cloudflare DNS-01 token workflow

Let's Encrypt DNS-01 renewal for `*.swocts.com` certificates uses a Cloudflare
API token read from OpenBao at renewal time. No static copy of the Cloudflare
token lives under `/etc/letsencrypt`; certbot writes only a short-lived runtime
file under `/run/swocts/`.

## Where the token lives

- OpenBao KV v2: `secret/opengrc/cloudflare-dns` field `token`
  (`https://openbao.swocts.com:8200`), written with the root token and read by
  a dedicated read-only policy.
- OpenBao policy: `certbot-cloudflare-dns` — read only on
  `secret/data/opengrc/cloudflare-dns`.
- OpenBao periodic token (`period=720h`, display name
  `certbot-cloudflare-dns`): stored root-only at
  `/root/openbao-offline/certbot-cloudflare-dns-token.txt` on `pve3`, copied
  root-only to `/etc/swocts/openbao-certbot-token` on the hosts that run
  certbot (OpenMetadata VM `172.16.16.89` and NPM/OpenBao CT 111).
- The pve3 weekly job `/usr/local/sbin/openbao-renew-opengrc-tokens.sh`
  renews this periodic token along with the OpenGRC metadata and evidence
  tokens.

## Deployed hosts

### OpenMetadata VM (`172.16.16.89`)

Certbot lineages: `openmetadata.swocts.com`,
`swocts-internal-20261228` (NPM certificate 117, 14 SANs including
`vault-personal.swocts.com`), `immich.swocts.com` (NPM certificate 119).

- `/usr/local/sbin/swocts-cloudflare-token-sync` (root, mode 750) — reference
  copy: [`swocts-cloudflare-token-sync`](swocts-cloudflare-token-sync).
- `/etc/systemd/system/certbot.service.d/10-openbao-credentials.conf` — runs
  the sync as `ExecStartPre` before `certbot renew`; reference copy:
  [`10-openbao-credentials.conf`](10-openbao-credentials.conf).
- `/etc/swocts/openbao-certbot-token` (root, mode 600) — read-only OpenBao
  token.
- Every `/etc/letsencrypt/renewal/*.conf` uses
  `dns_cloudflare_credentials = /run/swocts/cloudflare.ini`.
- The sync script fetches `secret/opengrc/cloudflare-dns`, writes
  `/run/swocts/cloudflare.ini` atomically with mode 600, and fails closed if
  OpenBao is unavailable or the secret is missing.
- Renewal deploy hooks still upload renewed certificates to NPM; see
  [`../npm-cert-sync/`](../npm-cert-sync/README.md).

### CT 111 (NPM / OpenBao host)

Certbot lineages: `artex.swocts.com`, `openbao.swocts.com` (the retired
`fleet.swocts.com` lineage may remain until the Fleet host is removed). Same
script, drop-in and root-only token path; renewal configs use
`/run/swocts/cloudflare.ini`.

## Rotation procedure

The current Cloudflare token remains active until the operator retires it.

1. Put the new Cloudflare API token in OpenBao (root token, never on the
   command line or in shell history):
   `POST /v1/secret/data/opengrc/cloudflare-dns` with `{"data":{"token":"..."}}`.
   Set `purpose` and `owner` alongside it.
2. Run `/usr/local/sbin/swocts-cloudflare-token-sync` on the OpenMetadata VM
   and CT 111; check it prints `cloudflare DNS token synced from OpenBao`.
3. Verify renewal without issuing production certificates:
   `certbot renew --dry-run --no-random-sleep-on-renew` on both hosts.
4. Disable the old Cloudflare token in the Cloudflare dashboard and confirm the
   new token has only Zone:DNS:Edit for `swocts.com`.

The `certbot.service` drop-in also refreshes the runtime file whenever the
systemd timer runs, so a reboot cannot leave a stale `/run/swocts/` file.

## Verification recorded 29 December 2026

- `secret/opengrc/cloudflare-dns` written (HTTP 200); policy
  `certbot-cloudflare-dns` written (HTTP 204); read-only periodic token read
  the secret (HTTP 200).
- OpenBao token renewal ran on pve3: `certbot-cloudflare-dns-token.txt HTTP 200`.
- `certbot renew --dry-run` passed on the OpenMetadata VM (3/3 lineages) and
  CT 111 (3/3 lineages) using `/run/swocts/cloudflare.ini`.
- `/etc/letsencrypt/cloudflare.ini` removed from both hosts.

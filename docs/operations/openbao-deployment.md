# OpenBao deployment

OpenBao is the machine-secret store for the SWOCTS estate. OpenGRC keeps the
non-human identity register, purpose and ownership; OpenBao owns the secret
value. OpenGRC reads **KV v2 metadata only** (see
`docs/integrations/openbao.md` and ADR 0029).

## Current runtime (updated 28 December 2026, 22:25 UTC)

OpenBao is currently served by the Docker container `openbao` on **CT111 / NGXPM**
(`172.16.16.11:8200`), deployed from `/opt/openbao`:

- `docker-compose.yml` builds `openbao:local`, binds `172.16.16.11:8200:8200`,
  runs read-only with dropped capabilities, and mounts `/opt/openbao/openbao.hcl`,
  `/opt/openbao/tls`, and `/opt/openbao/raft`.
- `/opt/openbao/secrets/` holds the init payload, unseal keys, OpenGRC metadata
  token and raft backup token (mode-restricted root files).
- DNS `openbao.swocts.com` resolves to `172.16.16.11` on both TechDNS servers; TLS
  verification succeeds for the API (`https://openbao.swocts.com:8200/v1/sys/health`).
- The earlier VM `1038` deployment on `pve3` (`172.16.16.90`) was stopped when
  the container was cut over and is left `onboot=0` as a rollback copy. Do not
  start it while DNS points at CT111; both copies share the same Raft cluster ID
  and would cause a split-brain write divergence.
- The `pve3` cron `/usr/local/sbin/openbao-backup.sh` and the OpenGRC
  `OPENBAO_URL=https://openbao.swocts.com:8200` wiring continue to work through
  the container endpoint. The offline copy of the root token, recovery shares
  4-5, metadata token and raft backup token remains in `/root/openbao-offline/`
  on `pve3` (mode 600).

The rest of this runbook records the original VM deployment details and remains
useful for recovery/rollback. Prefer the container runtime while it is active.

## Host

| Item | Value |
|---|---|
| Proxmox VM | `1038`, name `OpenBao` (ID reused after Infisical was destroyed) |
| Address | `172.16.16.90/24`, gateway `172.16.16.16` |
| Internal DNS | `openbao.swocts.com` A `172.16.16.90` on TechDNS1 and TechDNS2 |
| OS | Ubuntu 24.04 cloud image, `ubuntu` SSH user, Proxmox cloud-init |
| Resources | 2 vCPU, 4 GiB RAM, 20 GiB on `SlowContainers`, `onboot=1` |
| Version | OpenBao `2.7.4` (`bao` binary in `/usr/local/bin/bao`) |
| TLS | Let's Encrypt `openbao.swocts.com` via Cloudflare DNS-01; certbot timer renews it and `/etc/letsencrypt/renewal-hooks/deploy/openbao-tls.sh` copies the certificate to `/etc/openbao/tls/` and reloads OpenBao |
| Listener | `0.0.0.0:8200` TLS, cluster listener `127.0.0.1:8201` |
| Storage | Raft at `/var/lib/openbao/raft` |
| Swap | disabled (`swapoff -a`, fstab comment); OpenBao 2.7 removed `mlock` support |

SSH is reachable as `ubuntu@172.16.16.90` from `pve3` root. The VM has no
public ingress rule; it is on the internal VLAN only.

## Initialisation and keys

OpenBao was initialised with 5 unseal shares, threshold 3.

- `/root/openbao-init.json` on the VM (mode 600) holds the init payload.
- Three shares are stored on the VM at `/root/openbao-unseal-keys` (mode 600)
  for automatic unseal after a reboot; `/usr/local/sbin/openbao-unseal.sh` runs
  from `openbao-unseal.service`.
- Two recovery shares, the root token and the OpenGRC metadata token are also
  kept offline in `/root/openbao-offline/` on `pve3` (mode 700, files mode 600):
  `recovery-shares-4-5.txt`, `root-token.txt`, `opengrc-token.txt`.
- Do not put any of these files in git, tickets or chat.
- Reboot test: after a VM restart, both `openbao` and `openbao-unseal` must be
  active and `/v1/sys/health` must report `"sealed":false`.

## KV v2 and scoped reader

KV v2 is mounted at `secret/`. The policy `opengrc-metadata-reader` grants only:

```hcl
path "secret/metadata" {
  capabilities = ["list"]
}
path "secret/metadata/*" {
  capabilities = ["read", "list"]
}
```

No `secret/data/*` capability is granted. The OpenGRC token is a periodic
service token (720h) with that policy only; `/etc/cron.d/openbao-token-renew`
on the VM renews it weekly using the root-only token file
`/root/opengrc-openbao-token.txt`.

Verified with a temporary secret: metadata GET returned `200`, data GET returned
`403`. The smoke secret was deleted after the test.

## OpenGRC configuration

On `opengrc-prod` (`~/opengrc/.env`):

```dotenv
OPENBAO_URL=https://openbao.swocts.com:8200
OPENBAO_TOKEN=<output of /root/openbao-offline/opengrc-token.txt on pve3>
OPENBAO_SECRETS_TOKEN=<separate read-only connector-secrets token>
OPENBAO_KV_MOUNT=secret
OPENBAO_TIMEOUT=15
```

Then run inside the app container:

```bash
php artisan config:clear
php artisan opengrc:openbao:sync --dry-run
php artisan opengrc:openbao:sync
```

The Estate and access page shows OpenBao as configured when both URL and token
are present. Secret values are never rendered; the API and page only show
metadata such as the current version's created time.

### Evidence connector runtime token (ADR 0073)

`OPENBAO_SECRETS_TOKEN` is a second, separate token scoped to `read` on the
evidence-source KV **data** paths only, for example:

```hcl
path "secret/data/opengrc/wazuh-api" { capabilities = ["read"] }
path "secret/data/opengrc/patchmon-api" { capabilities = ["read"] }
path "secret/data/opengrc/gophish-api" { capabilities = ["read"] }
path "secret/data/opengrc/openmetadata-reader" { capabilities = ["read"] }
path "secret/data/opengrc/opnsense-api" { capabilities = ["read"] }
```

Do not grant `secret/data/opengrc/*`: the prefix also holds OIDC client secrets,
the OpenGRC API reader token and other non-evidence credentials. Register the
runtime token as a non-human identity, rotate it on the same schedule as the
metadata token and keep both tokens distinct.

To migrate an existing evidence source to runtime credentials:

1. Write the connector credential fields (`base_url` optional, `username`,
   `password`, `patching_username`, `patching_password`, `token`, `key`,
   `secret`) to its `secret/opengrc/<name>` path, matching the key names the
   connector reads.
2. Set `secret_reference` to `openbao://secret/opengrc/<name>` on the source;
   saving strips any stored credential fields from `configuration`.
3. Run `php artisan opengrc:evidence:collect --source=<id> --dry-run` to prove
   the runtime credential works before the next live collection.

## Secret layout convention

Store secrets under `secret/opengrc/<name>` and register the matching
non-human identity with `openbao://secret/opengrc/<name>`. Current paths on the
container runtime (28 December 2026):

| Identity | Reference |
|---|---|
| Wazuh API reader | `openbao://secret/opengrc/wazuh-api` |
| PatchMon API reader | `openbao://secret/opengrc/patchmon-api` |
| PatchMon Authentik OIDC client | `openbao://secret/opengrc/patchmon-oidc` |
| Vaultwarden Authentik OIDC client | `openbao://secret/opengrc/vaultwarden-oidc` |
| Homepage machine API reader | `openbao://secret/opengrc/homepage-api` |
| GoPhish API reader | `openbao://secret/opengrc/gophish-api` |
| OpenMetadata bot reader | `openbao://secret/opengrc/openmetadata-reader` |
| Scanopy API reader | `openbao://secret/opengrc/scanopy-api` |
| OpenGRC API reader (machine) | `openbao://secret/opengrc/opengrc-api-reader` |
| Forgejo API reader | `openbao://secret/opengrc/forgejo-api` |
| Nginx Proxy Manager automation | `openbao://secret/opengrc/npm-automation` |
| Homepage dashboard credential bundle | `openbao://secret/opengrc/homepage-credentials` |

`opengrc:openbao:sync` checks the identities that have an `openbao://`
reference and refreshes `last_rotated_at`, `next_rotation_at` and
`secret_synced_at` from KV v2 metadata only; it never reads secret values.
The OpenGRC OpenBao metadata reader has no KV reference because it is the client
token itself.

Write values with the OpenBao API or `bao kv put secret/opengrc/<name> ...` from
a root session on the runtime; consumers read them only through their own
least-privilege path. Do not store secret values in OpenGRC fields, logs or
browser output.

OPNsense is the one remaining external credential store: the home firewall
(`172.16.16.16`) admin credential is held only by the operator, so a dedicated
read-only API key still needs to be generated in the OPNsense UI and written to
`secret/opengrc/opnsense-api`. The separate lab NGFW (`172.16.16.99`) root API
key remains in its owner-only file on the workstation until that service is
onboarded as its own identity.

## Backups

The Raft storage remains on the VM disk and is covered by the nightly Proxmox
backup of VM `1038`. Before schema or OpenBao upgrades, also take:

```bash
bao operator raft snapshot save /root/openbao-backup-$(date +%Y%m%d).snap
```

Copy snapshots to the encrypted offsite backup share on `pve3` (root-only).

## Operations notes

- OpenBao 2.7 removed CLI/API audit-device enablement; configure audit
  declaratively in `openbao.hcl` during the next maintenance restart.
- To rotate the OpenGRC metadata token: create a new periodic token with the
  same policy, update `OPENBAO_TOKEN` on `opengrc-prod`, restart the app/worker
  containers, verify `opengrc:openbao:sync --dry-run`, then revoke the old
  token.
- To restore the VM, restore the Proxmox backup (or rebuild VM `1038` from the
  Ubuntu cloud image, reinstall the same OpenBao version and certificate, and
  unseal using the recovery shares from `pve3`).
- The Infisical VM that previously used ID `1038` was backed up to
  `/mnt/pve/Backup_Share/dump/vzdump-qemu-1038-2026_12_28-03_17_32.vma.zst`
  (11 GiB) on `pve3`, then shut down and destroyed on 28 December 2026.
- Point `openbao.swocts.com` at NPM/Authentik only if a browser UI is exposed
  beyond the internal TLS endpoint; the API stays on `:8200` with the scoped
  token.

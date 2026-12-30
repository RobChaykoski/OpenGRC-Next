# OpenBao secret metadata

OpenBao is the secret store; OpenGRC is the identity register. OpenGRC records a
`secret_reference` and reads **KV v2 metadata** to keep the rotation date honest.
The identity register never reads the secret value; only evidence connectors
fetch their own referenced credential at collection time through a separate
runtime token (ADR 0073).

See ADR 0029 for the boundary. OpenBao is an MPL-2.0, separately deployed secret
manager; it is optional. For the single-node pilot deployment, TLS, unseal
shares, snapshots and token rotation see
`docs/operations/openbao-deployment.md`.

## Configure

```dotenv
OPENBAO_URL=https://bao.example.com
OPENBAO_TOKEN=<read-only metadata token>
OPENBAO_SECRETS_TOKEN=<read-only connector secrets token>
OPENBAO_KV_MOUNT=secret
OPENBAO_TIMEOUT=15
```

`OPENBAO_TOKEN` is metadata-only. `OPENBAO_SECRETS_TOKEN` is optional and is
used only by evidence connectors to read their referenced credential paths; see
"Evidence connector runtime credentials" below.

The token is a read-only metadata reader. A minimal policy:

```hcl
path "secret/metadata/opengrc/*" {
  capabilities = ["read", "list"]
}
```

The metadata token must not grant `read` on `secret/data/*`, root, or `sudo`.
TLS only. The token is itself a non-human identity: register it in the identity
register and rotate it. Connector credential reads use the separate
`OPENBAO_SECRETS_TOKEN` described below.

## Reference convention

In a non-human identity, set the secret reference to:

```text
openbao://secret/opengrc/wazuh-api
```

- `secret` is the KV mount.
- `opengrc/wazuh-api` is the metadata path.
- `openbao://opengrc/wazuh-api` uses the configured default mount.
- A pasted data path `openbao://secret/data/opengrc/wazuh-api` is accepted; the
  `data/` segment is stripped.

The sync reads:

```http
GET /v1/secret/metadata/opengrc/wazuh-api
X-Vault-Token: <token>
```

It uses the current version's `created_time` as the rotation date. It does not
call `/v1/secret/data/...`.

## Run the sync

```bash
php artisan opengrc:openbao:sync --dry-run
php artisan opengrc:openbao:sync
```

The command updates:

| Field | Source |
|---|---|
| `last_rotated_at` | Current KV version `created_time` |
| `next_rotation_at` | Last rotation + the identity's rotation interval |
| `secret_synced_at` | Sync time |

It does **not** change status, rotate a credential or read a secret. The daily
`opengrc:identities:review` command still marks an identity expired or rotation
due; rotate the credential in OpenBao and the consumer, verify the old credential
is rejected, then record the review.

Schedule the sync if you run OpenBao:

```cron
15 * * * * cd /var/www/opengrc && php artisan opengrc:openbao:sync >> storage/logs/openbao.log 2>&1
```

## Failure handling

| Status | Meaning | Action |
|---|---|---|
| `200` | Metadata returned | Update the rotation date |
| `403` | Token lacks metadata read | Fix the policy; do not broaden to data |
| `404` | Path or mount is wrong | Fix the reference; do not guess |
| `5xx` / network | OpenBao unavailable | Fail; keep the previous date and show `secret_synced_at` as stale |

A failed sync leaves the record unchanged and exits non-zero. A stale sync is not
a rotated credential.

## What this does not do

- The metadata sync reads no secret value, no `data` path and no dynamic lease
  credential; evidence connectors have their own narrowly scoped runtime reader
  (ADR 0073).
- No automatic rotation or revocation.
- No PKI private-key or transit-key export.
- No OpenBao audit-log ingestion.
- No replacement for the identity register's owner, purpose, scope and review.

## Security notes

- The token is a read-only metadata credential, not a root token.
- Do not put the token in the repository, a ticket or an AI prompt.
- A secret reference is not secret, but it reveals the path and the system; treat
  the register as internal.
- A metadata sync proves a version exists; it does not prove the consumer was
  updated or the old credential was revoked. Check both.
- If OpenBao is unavailable, the register keeps the last known date and marks the
  sync time; do not overwrite it with today's date to make the page green.

## Evidence connector runtime credentials

Evidence sources can reference a secret instead of storing credentials. Set
`secret_reference` on the source (Admin -> Evidence sources), for example
`openbao://secret/opengrc/wazuh-api`. The source keeps non-secret settings such
as `base_url`; credential fields are stripped on save and fetched in memory when
collection, dry-run or the connection test runs. Sources without a reference
keep using their stored configuration until migrated.

Use a **separate** runtime token for this, not the metadata token:

```dotenv
OPENBAO_SECRETS_TOKEN=<read-only connector secrets token>
```

Minimal policy, granting only the evidence-source paths (never
`secret/data/opengrc/*` as a wildcard while other secrets such as OIDC clients
and API tokens share the prefix):

```hcl
path "secret/data/opengrc/wazuh-api" {
  capabilities = ["read"]
}
path "secret/data/opengrc/patchmon-api" {
  capabilities = ["read"]
}
path "secret/data/opengrc/gophish-api" {
  capabilities = ["read"]
}
path "secret/data/opengrc/openmetadata-reader" {
  capabilities = ["read"]
}
path "secret/data/opengrc/opnsense-api" {
  capabilities = ["read"]
}
```

The resolver accepts only references under `opengrc/` and only overlays
connection fields (`base_url`, `username`, `password`, `patching_username`,
`patching_password`, `token`, `key`, `secret`). The secret payload keys should
match those field names. An OpenBao error or a payload with no recognised field
fails the collection/job visibly; there is no fallback to stale stored
credentials. See ADR 0073.

## Manual secret checkout and audit ingestion

See ADR 0075. Manual checkout is a two-person workflow in
**Registers → Secret checkouts**:

1. an editor/admin requests one registered OpenBao identity with a written
   purpose and token TTL (default 5 minutes, maximum configured);
2. a different administrator approves or denies it; self-approval is rejected;
3. the requester claims a short-lived, one-use, path-scoped OpenBao token via the
   UI action or `POST /api/v1/secret-checkouts/{id}/claim`; the token is shown
   once and never stored in OpenGRC;
4. OpenBao audit metadata is shipped by the CT111 shipper to
   `POST /api/v1/openbao/audit-events` (scope `openbao.audit.write`, client
   bound, batch SHA-256 verified) and appears under **Registers → OpenBao
   checkouts**, classified as machine consumer, authorized manual checkout,
   unapproved manual access or break-glass/root.

Configuration:

```dotenv
OPENBAO_CHECKOUT_TOKEN=<OpenBao broker token: checkout-* policy + token create only>
OPENBAO_CHECKOUT_AUTHORIZATION_MINUTES=30
OPENBAO_CHECKOUT_MAX_TTL_MINUTES=15
```

The broker token is not the metadata reader or evidence-secrets token. It must
not have `secret/data/*` read capability. The shipper token is a separate OpenGRC
Sanctum token with only `openbao.audit.write`; its env file is root-only on
CT111. See `docs/operations/openbao-deployment.md` for the policy and shipper
runbook.

## Limits

- KV v2 metadata only for the rotation sync.
- No lease, dynamic-secret, PKI or transit metadata.
- No write-back, automatic rotation or revocation; checkout broker only mints
  short-lived read tokens.
- Audit ingestion is metadata-only (`secret/data/*` request events); values,
  bodies and raw tokens never reach OpenGRC.
- The sync is a command, not a background service; schedule it or run it on
  change.

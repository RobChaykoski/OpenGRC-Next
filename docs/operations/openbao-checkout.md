# OpenBao manual checkout broker and audit shipper

Implements ADR 0075. Runbook for the OpenBao-side setup, the OpenGRC broker
token and the metadata-only audit shipper.

## 1. OpenBao policies and tokens

Create the checkout broker policy on the OpenBao runtime (root session on CT111):

```hcl
# openbao-checkout-broker
path "sys/policies/acl/checkout-*" {
  capabilities = ["create", "update", "delete"]
}

path "auth/token/create/openbao-checkout" {
  capabilities = ["update"]
}
```

Also create one token role so the broker can mint a token carrying the
per-checkout policy without the broker token itself holding those policies:

```hcl
bao write auth/token/roles/openbao-checkout \
  allowed_policies_glob="checkout-*" \
  orphan=true renewable=false token_ttl=900 token_max_ttl=900
```

Do **not** add `secret/data/*` or metadata read to this policy. Create a
periodic service token for OpenGRC with this policy only and store it:

- in OpenGRC's `opengrc-prod` `.env` as `OPENBAO_CHECKOUT_TOKEN` (mode 600 root
  only; restart app/worker after adding);
- optionally at `/opt/openbao/secrets/checkout-broker-token.txt` on CT111
  (mode 600) for recovery.

Register the broker as a non-human identity in OpenGRC (type service_account,
system OpenBao, owner assigned, 90-day rotation). Never print the token value.

The existing `openbao-evidence-secrets`, `openbao-metadata-reader`,
`certbot-cloudflare-dns` and `openbao-raft-backup` identities remain separate;
none of them is a human checkout token.

## 2. OpenGRC side

After deploying OpenGRC with the migration and config:

```bash
php artisan opengrc:migrations:manifest
php artisan migrate --force
php artisan config:clear
```

Configure on `opengrc-prod` `.env`:

```dotenv
OPENBAO_CHECKOUT_TOKEN=<broker token>
OPENBAO_CHECKOUT_AUTHORIZATION_MINUTES=30
OPENBAO_CHECKOUT_MAX_TTL_MINUTES=15
```

## 3. Audit shipper on CT111

The shipper reads `/opt/openbao/audit/audit.log` incrementally, keeps only
`secret/data/*` request entries, computes batch `sha256` over canonical JSON,
and posts to:

```http
POST https://opengrc.swocts.com/api/v1/openbao/audit-events
Authorization: Bearer <openbao-audit scoped token>
Content-Type: application/json
```

- OpenGRC token: create a dedicated service account/token on the OpenGRC host
  with `--client=openbao-audit --ability=openbao.audit.write`; write it to
  `/etc/swocts/opengrc-openbao-audit.env` on CT111 (root, mode 600).
- Script: `/usr/local/sbin/openbao-audit-opengrc.py` (stdlib Python 3), state
  file `/var/lib/openbao-audit-shipper/offset.json`.
- Schedule: every minute via `/etc/cron.d/openbao-audit-opengrc`.
- The shipper never sends request tokens, response data, request bodies or
  secret values; it sends only the event metadata fields validated by the API.
  The API rejects bad checksums and paths outside `secret/data/`.

The authoritative audit log remains `/opt/openbao/audit/audit.log`, rotated by
logrotate and shipped to Wazuh by the existing agent. The OpenGRC shipper is a
metadata fan-out for the checkout register, not a replacement for Wazuh or
OpenBao's own audit file.

## 4. Monitoring

- Check `Registers → OpenBao checkouts` for `Unapproved manual access` or
  `Break-glass / root` events.
- Alert if no shipper events arrive for more than 10 minutes while OpenBao is
  healthy, or if the shipper log reports HTTP errors.
- Approved checkout tokens expire after their TTL; issued/approved checkout
  rows past expiry are marked expired every five minutes by
  `opengrc:openbao:checkouts:expire`.

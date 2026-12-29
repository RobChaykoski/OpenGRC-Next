# 0073 — Evidence connectors fetch their own credentials from OpenBao at runtime

Status: accepted
Date: 2026-12-29

## Context

ADR 0029 made OpenGRC read OpenBao KV v2 metadata only, so the identity
register can prove a secret was rotated without the GRC database holding a
copy. Evidence sources still stored their connector credentials encrypted in
the `configuration` column, which left a second secret store inside OpenGRC and
duplicated rotation.

Connectors run inside the OpenGRC app and worker and need the credential value
to call the upstream API. They can fetch it from OpenBao at collection time
without OpenGRC becoming a credential broker for browsers or third parties.

## Decision

1. **Evidence sources keep a reference, not a copy.** `evidence_sources` has a
   nullable `secret_reference` such as `openbao://secret/opengrc/wazuh-api`.
   When set, saving the source strips credential fields (`password`, `token`,
   `patching_password`, `key`, `secret`) from `configuration`.
2. **A separate runtime token reads connector secrets.** `OPENBAO_SECRETS_TOKEN`
   is distinct from the metadata token in `OPENBAO_TOKEN`. It is scoped to
   `read` on the specific `secret/data/opengrc/<name>` paths used by evidence
   sources, never root, never `sudo`, never metadata-wide write. The metadata
   token keeps no data-path capability.
3. **Only the allowlisted prefix and credential keys.** The reader accepts
   `openbao://` references under `opengrc/` with safe path segments, and the
   resolver overlays only connection fields (`base_url`, `username`, `password`,
   `patching_username`, `patching_password`, `token`, `key`, `secret`). A secret
   cannot change collection policy flags.
4. **Resolution is in memory and fails visibly.** Collection, dry-run and the
   admin connection test resolve the source to an in-memory clone before the
   connector runs. The clone is never saved. A missing token, 403/404, bad
   payload or unrecognised field fails the job/source visibly; there is no
   silent fallback to stale stored credentials.
5. **Existing encrypted configurations keep working.** A source without
   `secret_reference` behaves exactly as before until it is migrated.
6. **Secret values never reach output.** The reader reports the HTTP status and
   reference, never the response body or values; the admin form and infolist
   show the reference and credential source only.

## Consequences

- OpenGRC no longer stores evidence-source credentials once a reference is set,
  and rotation in OpenBao takes effect on the next collection.
- OpenBao becomes required for sources that use a reference; an OpenBao outage
  fails those collections visibly instead of using a stale copy.
- The runtime token is another credential to register as a non-human identity,
  scope narrowly and rotate. It can read every path granted to it, so grant only
  the evidence-source paths, not `secret/data/opengrc/*`.
- Browser users still never receive the value; the token is used only by the
  server-side collection path.

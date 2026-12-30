# 0075 — OpenBao manual checkouts require OpenGRC approval; audit metadata flows back

Status: accepted
Date: 2026-12-30

## Context

OpenBao holds the machine secrets. Its file audit device records every request
(with secret values HMAC-hashed), and Wazuh archives/alerts on that log. OpenGRC
keeps the non-human identity register, ownership, rotation and review. However:

- a person holding a data-path token could read a secret without a recorded
  OpenGRC approval;
- OpenGRC does not ingest OpenBao KV data-path audit events, so the register
  cannot show who checked out which secret or whether it was approved;
- the manual path needed to be short-lived, one-use and path-scoped.

## Decision

1. **OpenGRC is the authorization point for manual secret checkout.** A person
   requests access to one registered OpenBao identity with a written purpose and
   a bounded token TTL (default 5 minutes, maximum configured). A different
   administrator must approve it (separation of duties); the requester cannot
   approve their own request. Approval expires after a bounded window.
2. **OpenGRC brokers a path-scoped one-time OpenBao token, never the secret.**
   On claim, the OpenGRC checkout broker token creates a temporary policy that
   grants `read` on exactly one `secret/data/opengrc/...` path, mints a
   `num_uses=1`, non-renewable token with that policy and no default policy, and
   returns the token value once to the requester. The token value and secret
   value are never stored in OpenGRC. The checkout row stores only the policy
   name, non-secret accessor and timestamps.
3. **The broker cannot read secrets.** `OPENBAO_CHECKOUT_TOKEN` is a separate
   identity with permission to create/delete `checkout-*` policies and create
   tokens; it has no `secret/data/*` or metadata read capability. The metadata
   reader and evidence-secrets reader remain separate identities.
4. **Metadata-only audit ingestion.** A shipper on the OpenBao host reads the
   OpenBao audit file for KV `secret/data/*` requests and posts sanitized events
   (request id, time, operation, path, allowed flag, token display name/policies,
   HMAC accessor, remote address) to OpenGRC's `openbao.audit.write` scoped API.
   Batch SHA-256 and per-event stored SHA-256 are verified; no secret value,
   request body or raw token is accepted. Events are classified as machine
   consumer, authorized manual checkout, break-glass/root or unapproved manual
   access, and matched to the checkout row when a checkout policy was used.
5. **Manual checkout evidence stays auditable.** OpenBao audit retains the
   authoritative HMAC-hashed request/response record; OpenGRC retains approval,
   claim, expiry and matched audit metadata in its own tables. Expiry is a
   scheduled fail-safe; an unclaimed approval or expired token is marked expired.

## Consequences

- Normal manual checkout requires two people and leaves an OpenGRC record plus
  OpenBao audit evidence.
- The broker token is a high-value credential: it can mint read tokens for one
  path at a time but cannot read secrets itself. It must be stored root-only in
  the OpenGRC environment, rotated, and never logged.
- The root token remains an offline break-glass credential and must not be used
  for routine checkouts. Its use is visible in OpenGRC audit ingestion as
  break-glass; an operator should investigate any non-emergency root usage.
- OpenGRC now receives OpenBao audit metadata; this supersedes the "no OpenBao
  audit stream" limit in ADR 0029 for metadata-only checkout events. ADR 0029's
  boundary — OpenGRC never reads secret values and does not write secrets — is
  preserved.
- The shipper is best-effort; gaps are visible through stale/missing checkouts
  and OpenBao audit logs remain the system of record.

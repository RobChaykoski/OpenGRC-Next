# Command centre

The OpenGRC dashboard is the estate command centre. It sits at the top of the
existing Dashboard page (`/app`) and combines:

- live health of the registered systems and services;
- policy-gated control actions (probe, validation, collection, OpenBao sync);
- a prioritised action queue across services, APIs, findings, evidence,
  identities, patching and the catalog;
- a zero-trust assurance score and dimension gaps across identity, API
  authentication, secret management, MFA-gated access, transport, telemetry and
  ownership, with per-service assurance badges;
- OpenMetadata consolidation across catalog services;
- actual app-to-app API conversation metadata;
- an explainable access-policy and separation-of-duties panel with recent
  action audit metadata.

The command centre is arranged as quick-jump sections (Zero trust, Action queue,
Services, Catalog, API traffic, Policy and SoD), uses explicit labels alongside
colour for every state, has dark/light and empty/stale/error states, shows a
loading/disabled state while a browser action runs, and collapses the per-service
policy matrix until needed so the primary actions stay easy to scan.

It does not hide security behind buttons. Every action is authorised server-side
by the command centre policy before executing and is recorded in
`command_centre_actions`.

## Service registry and health probes

`config/command_centre.php` is the allowlist of systems and services. Each entry
carries:

| Attribute | Purpose |
|---|---|
| `health_url` | Unauthenticated GET to a health endpoint or auth boundary |
| `expected_statuses` | Accepted status codes (for example `[401]` for a Wazuh auth boundary) |
| `verify_tls` | `true` for every endpoint; no self-signed registry probes remain |
| `admin_url` | Console link, only rendered when policy allows it |
| `owner_email`, `owner_label` | ABAC ownership attribute |
| `criticality`, `category`, `environment` | ABAC attributes used by policy obligations |
| `api_target` | Label matching the API conversation recorder so the tile can link to traffic |

The current registry covers OpenGRC, Authentik, OpenBao, OpenMetadata, Wazuh,
PatchMon, Forgejo, GoPhish, OPNsense, Nginx Proxy Manager, Grafana/Prometheus,
Scanopy, Vaultwarden, RCCMS Reporting and Homepage.

The pilot probes the following internal services through Nginx Proxy Manager with
the Let's Encrypt `swocts-internal-20261228` certificate:
`https://opengrc.swocts.com/api/health`, `https://patchmon.swocts.com/api/v1/api/hosts`,
`https://scanopy.swocts.com/api/health`, `https://reporting.swocts.com/`,
`https://homepage.swocts.com/`, `https://nginx-proxy-manager.swocts.com/api/`,
`https://opnsense.swocts.com/` and `https://wazuh-api.swocts.com/`. The Wazuh
UI (`wazuh-ui.swocts.com`), the legacy `wazuh.swocts.com` alias and the Wazuh
manager API (`wazuh-api.swocts.com`) are all served with verified TLS through
NPM; the API hostname is an auth boundary returning `401` without credentials.

Every registry entry uses the real accountable owner email `rob@swocts.com`
instead of a generic shared mailbox, so the ABAC owner check and the
separation-of-duties rule compare a real signed-in identity. The owner label
still communicates the accountable role (platform, identity, secrets, network,
operations).

Nginx Proxy Manager fronts the internal HTTP-only services with verified TLS.
PatchMon, Vaultwarden, Forgejo, GoPhish, OpenGRC, OpenMetadata, Scanopy,
Reporting, Grafana and OCR Health use native Authentik OIDC. Homepage, the Wazuh
UI, Nginx Proxy Manager and OPNsense sit behind the Authentik embedded outpost
in proxy mode (SSO before the local application login). Vaultwarden keeps local
master-password login as a fallback while Authentik SSO is enabled; its native
clients still use the direct vault protocol.

`App\Services\CommandCentre\ServiceProbe` probes the endpoints concurrently with
a raw Guzzle client (not the Laravel HTTP facade) so health checks never appear
as business API conversations. It stores the latest snapshot in
`service_status_snapshots` with status `healthy`, `degraded`, `down` or
`unknown`, HTTP status, latency, sanitised error and checked time. A snapshot
older than `stale_after_minutes` (default 15) is shown as stale.

Run probes from the browser with **Refresh service status** (or the per-service
**Probe** button) or from the scheduler:

```bash
php artisan opengrc:command-centre:probe
```

The scheduler runs the command every five minutes. Probe URLs come only from
the allowlist; no credentials, bodies or query strings are sent or stored.

## Zero-trust assurance

`config/command_centre.php` carries a `zero_trust` attribute map per service:
`identity` (`authentik`, `token`, `local`), `scoped_api`, `secret_store`
(`openbao`, `internal`, `external`) and `transport` (`verified-tls`,
`self-signed-internal`, `internal-http`).

OpenGRC derives the remaining checks live:

| Dimension | Pass condition |
|---|---|
| Federated identity or scoped token | `identity` is `authentik` or `token` |
| Authenticated API boundary | `scoped_api` is true |
| Managed secret store | `secret_store` is `openbao` or `internal` |
| MFA-gated privileged access | policy requires MFA for the service or identity is Authentik |
| Verified TLS transport | `transport` is `verified-tls` |
| Fresh telemetry and probe | healthy, non-stale snapshot with an API conversation target |
| Named accountable owner | service has an owner label/email attribute |

The panel shows overall coverage, per-dimension passed/total counts and gap
service names, and each service card shows its own `Zero trust x/7` badge with
the missing checks in the title. Zero-trust gaps also add a prioritised item to
the action queue. Gaps are intentionally visible rather than hidden. After the
29 December closure pass the OPNsense read-only API credential is stored in
OpenBao `secret/opengrc/opnsense-api` and registered as a non-human identity,
so every registered service carries all seven zero-trust checks. Vaultwarden uses Authentik SSO, Homepage has a read-only scoped machine
API at `https://homepage-api.swocts.com/api/v1/homepage/` (Bearer token in
OpenBao `secret/opengrc/homepage-api`, UI still behind Authentik), and the
Wazuh manager API is reached through verified TLS at `wazuh-api.swocts.com`.

Zero-trust failure behaviour matches the rest of the command centre: policy
decisions default deny, probes mark unknown or down rather than healthy,
unhealthy sources and API failures enter the action queue, and every denied
action is audited. There is no single unrestricted "god mode" account: the
policy decision point, MFA obligation and separation-of-duties rules are
enforced server-side on every action.

## Access control: RBAC + ABAC + PBAC + separation of duties

`App\Services\CommandCentre\CommandCentreAuthorizer` is the policy decision
point. Every decision returns an allowed/denied state, an explainable reason and
any obligations.

### RBAC (roles)

Built on the existing three roles in `UserRole`:

| Role | Command centre capability |
|---|---|
| Viewer | Read the command centre, services, catalog, conversations and queue |
| Editor | Viewer capabilities plus safe read-only probes; console access only for owned services |
| Admin | Operations: validation, collection, OpenBao metadata sync, integration management, probing |

### ABAC (attributes)

Attributes come from the user and the service registry:

- user: role, email, confirmed two-factor authentication (`hasConfirmedTwoFactor`);
- service: `owner_email`, `criticality`, `category`, `environment`.

Consequences:

- An editor may open a service console only when their email matches the
  service `owner_email` (ownership attribute); otherwise the action is denied
  with `owner_required`.
- Critical/high services (and identity/secrets categories) require confirmed
  two-factor authentication before their console can be opened.
- A service owner cannot run maintenance on their own service, and a
  destructive action on a service owned by the actor is denied by the
  separation-of-duties rule.

### PBAC (policy rules)

Explicit rules are evaluated with default deny; there is no implicit allow:

| Action | Rule |
|---|---|
| `probe_services` | Editor/Admin; safe read-only; viewers denied |
| `run_validation`, `run_collection` | Admin + confirmed MFA |
| `sync_openbao` | Admin + confirmed MFA |
| `manage_integrations` | Admin + confirmed MFA |
| `open_admin_console` | Admin or owning editor; MFA obligation for critical/high or identity/secrets services |
| `run_maintenance` | Admin + MFA; denied for the service owner by SoD |
| `destructive` | Admin + MFA; denied for the owner; dual-control obligation is never satisfied by one person, so the rule denies until an independent approval workflow exists |
| `view_audit` | Admin |
| `view` | Any signed-in panel user |

Locks are shown explicitly on the dashboard with their reason and rule (for
example "Two-factor authentication is required for this action or for this
critical service"). High-risk actions are not available to a single actor, so
"god control" is constrained by role, attribute, policy and separation of duties
rather than one unrestricted account.

### Audit trail

Every attempt, including denials, is recorded in `command_centre_actions` with
user, action, optional service key, outcome (`succeeded`, `denied`, `failed`),
sanitised detail and time. The admin-only recent-actions table on the dashboard
shows the tail. Action requests are throttled for 10 seconds per user/action to
prevent accidental double-submit storms.

## Data loss prevention

The command centre shows aggregate DLP protections and detections without
exposing content or matched values:

- **Detections**: blocked and flagged events in the last 24 hours, critical/high
  events, unreviewed finding count and last detection time.
- **Protections**: native scanner active, upload scanning on/off, optional
  Presidio configuration, identifier type count, active DLP policy count and
  overdue policy reviews.
- **Quality**: 90-day false-positive rate, targets met, above target and
  insufficient-data types, with above-target identifier labels and links to
  Detection quality (`/app/dlp-quality`). Admins also get links to the DLP
  review queue and DLP policies in the admin panel.

Unreviewed or critical/high DLP findings, above-target detector quality, and
missing/overdue policy records add prioritised items to the action queue. The
view is aggregate-only: matched values, content, file names, hashes and
reviewer notes are never selected or rendered. DLP findings themselves store
metadata and a content hash, never the content.

## OpenMetadata consolidation and page alignment

The **Estate** page reads the OpenMetadata `catalog-inventory` counts
(databases, schemas, tables and columns) alongside governance coverage, and its
platform card uses the scoped Homepage machine API for category, service and
link counts. The **Data posture** catalog widget reads the same inventory record,
falls back to it when only inventory evidence exists, and takes the newest
collected time from inventory or governance evidence. Estate platform cards use
the latest service probe snapshot (falling back to configured when no snapshot
exists) so probe updates are reflected outside the command centre. These views
therefore agree with the command centre when another application updates its
metadata.

`App\Services\Evidence\Connectors\OpenMetadataConnector` reads the catalog
through the read-only bot token. In addition to per-service `catalog-governance`
evidence, it consolidates `catalog-inventory` evidence across all entities that
OpenMetadata exposes:

- database services, databases and database schemas;
- tables and columns (with per-service ownership and classification coverage);
- pipelines, dashboards, topics, ML models, domains and glossaries.

The command centre shows the consolidated counts, ownership/classification
coverage, top classification tags, mapped OpenGRC classifications and a
per-service table. It falls back to `catalog-governance` totals when an older
deployment has no inventory record. The connector only reads metadata; it never
reads sample data, table rows or profile values and never writes to OpenMetadata.

## Related monitoring

- **Grafana API Connectivity** (`https://health.swocts.com/d/api-connectivity/api-connectivity`)
  probes internal API health endpoints/boundaries with blackbox exporter.
- **OpenGRC API conversations** (`/app/api-conversations`) shows actual
  outbound/inbound API call metadata and safe error summaries.
- **Audit and evidence**: command centre action logs are operational metadata,
  not compliance evidence. Evidence records and the audit ledger remain
  authoritative for GRC evidence.

See `docs/operations/api-connectivity.md` for the internal API matrix, probe
list, composition and verification commands.

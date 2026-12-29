# API connectivity and conversation monitoring

This runbook covers the internal app-to-app API links for the SWOCTS estate
and the two places to monitor them:

1. **OpenGRC → Governance → API conversations** (`/app/api-conversations`) —
   metadata-only log of actual outbound and inbound API calls.
2. **Grafana → API Connectivity** (`https://health.swocts.com/d/api-connectivity/api-connectivity`)
   — blackbox reachability, HTTP status and latency probes for internal APIs.

It does not replace OpenGRC evidence records, the audit ledger or the Wazuh
detection pipeline. No API token, password, request body, response body, header,
cookie or query string is stored in the conversation log.

## Required internal connectivity

| Caller | Target | Endpoint / route | Auth and secret source | Monitor |
|---|---|---|---|---|
| OpenGRC | Authentik | `https://auth.swocts.com/application/o/opengrc/` OIDC discovery, token, userinfo | OIDC client in OpenGRC env; client secret in pilot secret material / OpenBao | `authentik-oidc`, `authentik-api-auth` |
| OpenGRC | OpenBao | `https://openbao.swocts.com:8200/v1/secret/metadata/...` | Scoped metadata-only token; KV metadata read/list only | `openbao-api` |
| OpenGRC | OpenMetadata | `https://openmetadata.swocts.com/api/...` | `OpenGRCReader` bot token, stored in OpenBao `secret/opengrc/openmetadata-reader` | `openmetadata-api`, `openmetadata-api-auth` |
| OpenGRC | Wazuh manager | `https://wazuh-api.swocts.com/...` | Read-only Wazuh user `opengrc_read`; credential in OpenBao `secret/opengrc/wazuh-api` | `wazuh-api` |
| OpenGRC | PatchMon | `https://patchmon.swocts.com/api/v1/api/...` for hosts; internal `/api/v1/patching/policies` for policies | API credential + `opengrc-reader` readonly user; stored in OpenBao `secret/opengrc/patchmon-api` | `patchmon-api` |
| OpenGRC | GoPhish | `http://172.16.16.41:3333/api/...` | Read-only API key; stored in OpenBao `secret/opengrc/gophish-api` | `gophish-api` |
| External/automation | OpenGRC | `https://opengrc.swocts.com/api/...` | Sanctum personal access tokens; scoped middleware for evidence write, stream and access decisions | `opengrc-api`, `opengrc-api-auth` |
| Authentik | Apps | OIDC callbacks configured per provider (Forgejo, OpenGRC, OpenMetadata, GoPhish, Scanopy, etc.) | Per-app OIDC client; Client IDs are in Authentik, secrets in each app/OpenBao | `authentik-oidc`, per-app probes |
| Prometheus blackbox | All internal APIs | Health endpoints or auth boundaries listed in `~/health-monitoring/prometheus/targets/local/api*.yml` on `opengrc-prod` | None; probes are unauthenticated and expect 200/204 or 401/403/302 | `blackbox-http-api*` |
| OpenGRC / machine consumer | Homepage API | `https://homepage-api.swocts.com/api/v1/homepage/status` and `/catalog` | Bearer token in OpenBao `secret/opengrc/homepage-api`; the Estate page reads `/status` for service/category/link counts | `homepage` service probe, Estate page, lab-status |

OpenGRC reads the Homepage API through `HOMEPAGE_API_URL`,
`HOMEPAGE_PORTAL_URL` and `HOMEPAGE_API_TOKEN`; `docker-compose.yml` passes
those variables into the `app` and `worker` containers. Leave them empty to
disable the Estate Homepage card and API conversation traffic.

Internal API probes deliberately target health endpoints or unauthenticated auth
boundaries. A `401`/`403` from an auth boundary is a success for the probe: it
proves the API is reachable and enforcing authentication. The authenticated
conversation itself is recorded by OpenGRC and visible on the API conversations
page.

Additional internal endpoints in the probe set:

- OpenGRC: `GET /api/health` (public liveness JSON; no data; verified TLS via NPM)
- OpenGRC: `GET /api/user` (expects `401` without a token)
- Authentik: `/-/health/ready/` (direct container) and discovery URL
- OpenBao: `/v1/sys/health`
- OpenMetadata: `/api/v1/system/version` and `/api/v1/users` (`401`)
- Forgejo: `/api/healthz` and `/api/v1/user` (`401`)
- PatchMon: `https://patchmon.swocts.com/api/v1/api/hosts` (`401`, verified TLS)
- GoPhish: `/api/campaigns/` (`401` on the internal listener)
- Nginx Proxy Manager: `https://nginx-proxy-manager.swocts.com/api/` (verified TLS)
- Scanopy: `https://scanopy.swocts.com/api/health` (verified TLS)
- Grafana: `/api/health`
- Wazuh: `https://wazuh-api.swocts.com/` (`401`, verified TLS via NPM; Wazuh UFW allows port 55000 only from OpenGRC `172.16.16.88` and NPM `172.16.16.11`)
- Homepage API: `https://homepage-api.swocts.com/api/v1/homepage/status` (`401` without Bearer token; `200` with scoped token; verified TLS via NPM)
- OPNsense: `https://opnsense.swocts.com/api/core/firmware/status` (`302` to login; verified TLS via NPM)
- OPNsense: `https://opnsense.swocts.com/` (web console `200`; verified TLS)

## OpenGRC API conversation log

Every outbound Laravel HTTP client call and every inbound `/api/*` request is
recorded in `api_conversation_events` when `API_CONVERSATION_RECORDING=true`
(the default).

Stored fields:

- direction (`outbound` or `inbound`)
- source app / target app label (sanitised service name, never a token or URL
  query)
- HTTP method, sanitised path (numeric/UUID segments become `{id}`), host
- response status code, latency in milliseconds, success flag
- sanitised error class and error summary for connection failures

Not stored or rendered: request/response bodies, headers, cookies, query
strings, tokens, passwords, raw user identifiers.

Configuration (`.env`):

```dotenv
API_CONVERSATION_RECORDING=true
API_CONVERSATION_RETENTION_DAYS=30
```

Retention is enforced by the scheduled `opengrc:api-conversations:prune`
command at 02:30 daily. The command supports `--dry-run` and `--days=`.

The page is available to authenticated panel users under **Governance → API
conversations** and is linked from the **Estate and access** page. It shows:

- calls, success rate, failures and average latency over the last 24 hours
- connections by source and target with status
- recent 60 metadata records with direction filters

## Prometheus, blackbox and Grafana

Monitoring lives on `opengrc-prod` in `~/health-monitoring` (separate stack from
the application containers):

- `blackbox/blackbox.yml` adds modules `http_api` and `http_api_insecure`
  (accept 200/204/3xx/401/403; redirects off; TLS verification on for public
  HTTPS probes and skipped only for the explicit insecure module).
- `prometheus/prometheus.yml` adds jobs `blackbox-http-api` and
  `blackbox-http-api-insecure`.
- `prometheus/targets/local/api.yml` holds all authenticated-boundary and
  health probes, including `https://wazuh-api.swocts.com/`; the insecure
  target file is now empty.
- `prometheus/rules/health.yml` adds `ApiProbeSlow` (probe duration > 2s for
  5m). The existing `TargetDown` alert covers `probe_success == 0`.
- `grafana/dashboards/api-connectivity.json` provisions the **API Connectivity**
  dashboard with probe health, latency, HTTP status, details table and a link
  back to OpenGRC API conversations.

After changing monitoring files:

```bash
docker exec ocr-monitoring-prometheus promtool check config /etc/prometheus/prometheus.yml
docker exec ocr-monitoring-prometheus promtool check rules /etc/prometheus/rules/health.yml
docker restart ocr-monitoring-blackbox
curl -fsS -X POST http://127.0.0.1:9090/-/reload
```

Targets appear in Prometheus after the file-SD refresh interval (up to 60s).

## Verification

```bash
php artisan test --filter=ApiConversationMonitoringTest
php artisan opengrc:api-conversations:prune --dry-run
curl -fsS https://opengrc.swocts.com/api/health
curl -fsS "http://127.0.0.1:9090/api/v1/query?query=probe_success%7Bjob%3D~%22blackbox-http-api.*%22%7D"
```

Expected: all 17 API probe series have `probe_success == 1`; OpenGRC's API
conversations page lists live connector calls with no credentials/query data.

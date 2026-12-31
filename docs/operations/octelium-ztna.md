# Octelium ZTNA verification

Verified 31 December 2026 against the live ZTNA VM `172.16.16.93`
(`ssh octelium-prod`, hostname `Octelium`). OpenGRC stays the GRC/evidence
authority; Octelium is the application-access enforcement plane and OPNsense
remains the network firewall/egress and telemetry point.

## Live state

| Item | Value |
|---|---|
| Cluster domain | `ztna.swocts.com` |
| Platform | Octelium v0.55.0 on K3s v1.37.4+k3s1 (single node) |
| Ingress | `octelium-ingress-dataplane` LoadBalancer on `172.16.16.93:443` |
| TLS | Wildcard certificate `CN=ztna.swocts.com`, SAN `*.ztna.swocts.com`, `*.local.ztna.swocts.com` |
| Identity provider | `authentik` OIDC issuer `https://auth.swocts.com/application/o/swocts-perimeter`; secret ref `authentik-oidc-client-secret-20261231` (older `authentik-oidc-client-secret` remains stored and is a cleanup candidate) |
| Human user | `swocts` (`rob@swocts.com`), groups `authentik Admins`, `swocts-grc-admins`, `swocts-platform-admins`; Authentik also has the `swocts-platform-admins` group |
| Groups in Octelium | `swocts-platform-admins` (has `octelium-api-full-access`) |
| Credentials/sessions | one admin token credential `swocts-cli-admin`; one active client session `swocts-lvpe94`; one active Linux device `linux-i85xmrs1` |
| OTel audit pipeline | `octelium-otel-healthcheck.timer` active every 5 min; last run healthy (`access_log_exists`, `collector_ready`, `normalizer_ready`, `normalizer_state_exists`, `service_endpoint`, `wazuh_agent_active`) |

## Service and policy posture

All user-facing services are non-public (`isPublic` unset) and require an
authorization policy; the public portal requires authentication. There are no
anonymous application services.

| Service | Upstream | Policy |
|---|---|---|
| `swocts-console.default` | `http://172.16.16.88:8092` | `swocts-console-allow` |
| `reporting.default`, `opengrc.default`, `artex.default`, `patchmon.default`, `scanopy.default`, `forgejo.default`, `immich.default`, `homepage.default`, `gophish.default` | Per-service internal upstreams | `zt-internal-apps-allow` |

`opengrc.default` was changed to `isPublic: true` on 31 December 2026 so a
browser can reach it after Octelium/Authentik login at `https://ztna.swocts.com`;
its authorization policy remains `zt-internal-apps-allow` (HUMAN users in
`swocts-platform-admins`). Direct unauthenticated requests now return `401`
with `x-octelium-unauthorized: true` instead of `404`; a logged-in browser
session is still required. Other internal apps remain non-public/client-only.

## Login loop fix (31 Dec 2026)

The subset of Authentik's `Octelium Perimeter` provider had an empty
`grant_types` list, so `/application/o/authorize/` returned
`invalid_request` (`Invalid grant_type for provider`) and the Octelium login
kept looping back to `/login`. Fixed the provider in Authentik to
`grant_types = ["authorization_code", "refresh_token"]` and restarted
`authentik-server-1` so workers reloaded the provider. Authorize now
redirects to `/if/flow/default-authentication-flow/` as expected. If the
loop ever returns, check `grant_types` on provider
`hNXECMIS7gutvJs9UtJdB1tOgpRDMacvXSjg0yJ5` first.
| `vaultwarden.default` | `http://172.16.16.80:80` | `zt-t0-admin-allow` |

All three application policies allow only `HUMAN` users with
`swocts-platform-admins` (plus the Authentik group membership carried in the
OIDC claims). Default-deny is therefore in force for internal apps.

Public edge checks from the workstation (`172.16.16.x`):

- `https://ztna.swocts.com/` -> `200`
- `https://portal.ztna.swocts.com/` -> `401` (unauthenticated portal requires login)
- `https://opengrc.ztna.swocts.com/` -> `401` unauthenticated after the public-ingress override (it was `404` while non-public; browser users must sign in at `https://ztna.swocts.com` first)
- direct `https://opengrc.swocts.com/app/login` -> `200` (unchanged)

`octeliumctl validate`/read-only queries used `--domain ztna.swocts.com`; the
host-local `octeliumctl` does not set the domain by default, so future commands
should pass the flag or set `OCTELIUM_DOMAIN`.

## Gaps found during verification

1. **Client tunnel test from the ZTNA host itself failed** while publishing
   `opengrc:18080` with both gVisor and kernel connect: `could not resolve
   Service: opengrc.default.local.ztna.swocts.com` (gVisor DNS to cluster DNS
   `100.64.0.27` timed out; kernel mode failed resolution). `octelium connect`
   reports "Connected successfully", and host interfaces `octelium-wg` /
   `octelium-bridge` exist on the ZTNA VM, so this may be a host-local tunnel
   conflict rather than a cluster fault. **Validate from a separate clean client
   endpoint (RTX or another VM) before declaring user access verified.**
2. `swocts-console.default` and `reporting.default` point at the same
   `172.16.16.88:8092` upstream; confirm which is the intended service and retire
   the duplicate if `swocts-console` is legacy.
3. Old OIDC secret `authentik-oidc-client-secret` is still present in the
   cluster; remove it after confirming no provider references it.
4. OpenGRC `config/command_centre.php` does not yet register Octelium as a
   zero-trust service/health entry; add it after a clean client-access test.
5. No per-role application policy yet beyond `swocts-platform-admins`; decide
   which services may be exposed to auditors/service owners and keep
   management WebGUI/API/SSH off ZTNA/WAF.

No credentials or secret values are stored in this document.

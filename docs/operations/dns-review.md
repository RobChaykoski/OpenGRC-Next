# DNS review — internal and external

Reviewed 31 December 2026 from the workstation (internal resolvers
`172.16.16.36` / `172.16.16.46`, public `1.1.1.1`), the Cloudflare API for
`swocts.com` (49 records), and Technitium CT 136/146 on pve3.

## Current shape

- **Internal authoritative DNS:** TechDNS1 CT 136 (`172.16.16.36`) and TechDNS2
  CT 146 (`172.16.16.46`) both serve the Technitium `swocts.com` zone plus
  reverse zones. Tested names answered identically on both servers.
- **External DNS:** Cloudflare `swocts.com` zone, 49 records. `*.ztna.swocts.com`
  CNAME -> `ztna.swocts.com`; `ztna.swocts.com` A -> `70.24.111.92`.
- **Split horizon is working:** internal active service names resolve to
  `172.16.16.11` (NPM), `openmetadata` to `172.16.16.89`, `ztna` and `*.ztna`
  to `172.16.16.93`, `perimeter` to `172.16.16.99`; public records for
  internal-only services (`openbao`, `openmetadata`, `discovery`, `wazuh*`,
  `homepage*`, `reporting`, `artex`, `patchmon`, `scanopy`, `ldap`,
  `authentik`, `nginx-proxy-manager`, `opnsense*`, `testai`) are absent.
- All 39 NPM proxy-host names have matching internal A/CNAME records; sampled
  internal HTTPS checks show `ssl_verify_result=0` (verified TLS).

## Verified internal targets

- `opengrc`, `auth`, `vault`, `vault-personal`, `immich`, `git`, `gophish`,
  `homepage`, `homepage-api`, `artex`, `patchmon`, `scanopy`, `reporting`,
  `wazuh`, `wazuh-api`, `wazuh-ui`, `discovery`, `openbao`,
  `nginx-proxy-manager`, `opnsense`, `opnsense-api`, `ldap`, `authentik`,
  `testai`, `perimeter` -> internal records present (most via NPM).
- `openmetadata.swocts.com` -> `172.16.16.89` (direct VM, verified TLS).
- `ztna.swocts.com` and `*.ztna.swocts.com` -> `172.16.16.93` internally and
  `70.24.111.92` externally (Octelium ingress; wildcard TLS certificate).

## Action list

### Internal (active services are good; optional cleanup/decisions)

1. **No missing internal record for any current NPM proxy host.** Keep the
   Technitium zone authoritative for these names.
2. Optional internal convenience records — decide whether these hosts should
   have names (they currently have none internal or are IP-only):
   - `openwebui.swocts.com` -> `172.16.16.32`
   - `ollama.swocts.com` -> `172.16.16.33`
   - `forgejo.swocts.com` -> `172.16.16.11` (alias; current NPM name is
     `git.swocts.com`)
   - `home-opnfw.swocts.com` -> `172.16.16.16` (Wazuh agent name in asset notes)
3. Internal service checks that are not DNS failures but need follow-up:
   - `longbox.swocts.com` returned `502` (NPM upstream dead).
   - `uap.swocts.com` returned `502` (NPM upstream dead; Parallax/UAP service).
   - `ldap.swocts.com` does not serve HTTPS; verify the intended LDAP/stream
     proxy and port (`389`/`636`).
   - `openbao.swocts.com` on HTTPS port 443 did not answer; OpenBao is bound
     to `:8200` by design — use `https://openbao.swocts.com:8200` or add an
     explicit SNI/proxy route if a 443 URL is required.
4. `swocts.com` / `www.swocts.com` internally resolve to `51.161.57.68`
   (website origin, HTTP 200) while public DNS uses Cloudflare proxy; decide
   whether internal should intentionally bypass Cloudflare or resolve to the
   public edge.

### External cleanup candidates (confirm ownership before deleting)

Cloudflare records that look legacy/dead from the estate notes or old hosting:
- `paypalmerightnow.swocts.com` CNAME `fanshawec.ca` (suspicious legacy name).
- Dead app records from the Pangolin retirement: `postiz`, `storage`,
  `juiceshop`, `western` (NPM hosts were removed; public records remain).
- Legacy DreamHost/WHC records: `ftp`, `mysql`, `ssh`, `webmail`, `mailboxes`,
  `www.mailboxes`, `www.webmail`, `autoconfig`, `cftd-gdgwindsor`,
  `www.swocts.com` CNAME `fmvluetl.mywhc.ca`, likely `mail.swocts.com` /
  `MX` if not current mail routing.
- `play.swocts.com` (`104.158.181.69`) — confirm whether still used.
- `discovery.swocts.com`: internal-only today (NPM proxy host exists, no
  Cloudflare A record). If external ODE access is required, add a public record
  deliberately; otherwise keep it internal.

Legacy public names absent from internal DNS are expected with split horizon;
do not add them internally unless the service is still needed. After external
cleanup, re-check that `*.ztna.swocts.com` and active public app records remain
intact.

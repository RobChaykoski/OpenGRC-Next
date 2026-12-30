# Fleet MDM package and host enrollment

Fleet runs without MDM cloud dependencies on `ocr-dev` as the `endpoint` profile
of `/home/ocrv2/opencyberrange/deploy/ecosystem-test/docker-compose.yml`:

| Item | Value |
|---|---|
| Fleet container | `ecosystem-test-fleet-1` (Fleet 4.95.0, free tier) |
| Database / Redis | `ecosystem-test-fleet-mysql-1`, `ecosystem-test-fleet-redis-1` |
| Listener | `172.16.16.44:8082` → container `8080` |
| Public URL | `https://fleet.swocts.com` via NPM CT 111 proxy host 80, cert 118 |
| SSO | Authentik SAML 2.0 (`fleet` application/provider) |
| Read-only API | `fleet-reporting@swocts.com` (global observer), credentials in VM 1088 `/home/rchaykoski/reporting/.env` |
| Enroll secret | Global secret in Fleet `enroll_secrets` table; treat as a secret and never print or commit |

## Approved package path

Hosts enroll with a fleetd package built from the official `fleetctl` release
matching the Fleet server version. Do not copy a prebuilt binary by hand.

1. Download `fleetctl_v4.95.0_linux_amd64.tar.gz` from the
   `fleetdm/fleet` `fleet-v4.95.0` release and verify its SHA-256 against the
   GitHub release digest
   `aa887d5c127b2a6a63882d46a7fd3bf2a489bef63e70edecd83e8a3eb9e3b155`.
2. Retrieve the global enroll secret from Fleet's database on `ocr-dev`
   (read it into a `0700`/`0600` temporary file; never paste it into a shell
   history or ticket). Transfer only with mode 600.
3. Build the package as the deploy user with a temporary `umask 022` (fleetctl
   requires the package staging directory to have mode 755), then immediately
   `chmod 600` the output:

   ```bash
   fleetctl package --type=deb --arch=amd64 \
     --fleet-url=https://fleet.swocts.com \
     --enroll-secret="$(cat /root-only/enroll-secret)" \
     --outfile=fleet-osquery.deb --disable-open-folder
   ```

   Record the generated package SHA-256 and installed versions. The 30 December
   2026 package was `fleet-osquery` **1.65.0** (Orbit 1.65.0, osquery 5.24.1),
   SHA-256
   `5bb4f273165803384eb13442cb35324d175923ed326f76f826b4bb49299bca02`.
4. Transfer the package with mode 600, install it on the target host, delete the
   package, and confirm the service:

   ```bash
   dpkg -i /tmp/fleet-osquery.deb
   rm -f /tmp/fleet-osquery.deb
   systemctl is-enabled orbit.service
   systemctl is-active orbit.service
   ```

   On a Proxmox LXC guest use `pct push <vmid> /tmp/fleet-osquery.deb
   /tmp/fleet-osquery.deb --perms 600` from `pve3` before running `dpkg -i` in
   `pct exec`.

The package writes `/etc/default/orbit` with the Fleet URL and enroll secret
and must stay root-only (mode 600). Orbit's database is mode 700. Delete all
temporary copies of the package and enroll-secret file after enrollment.

## First enrolled host — 30 December 2026

- Host: **CT 100 `scanopy`** (`scanopy.rccms.ca`), Debian GNU/Linux 13
  (trixie), Linux platform.
- Installed on `pve3` via `pct push` and `dpkg -i`; `orbit.service` enabled and
  active. Orbit 1.65.0, osquery 5.24.1.
- Fleet API `host_summary`: **1 host total / 1 online / 1 Linux / 0 offline**;
  host status online, enrolled as `scanopy.rccms.ca`.
- `infra_evidence_audit.py` re-posted all seven evidence streams; Fleet posture
  was accepted and passed with `hostsTotal=1`, `hostsOnline=1`, `hostsLinux=1`,
  Fleet 4.95.0, free tier, Authentik SSO enabled. CM-2 validation run: **1
  effective / 0 failed / 0 unknown**.
- Temporary package, enroll-secret file, downloaded fleetctl tarball and build
  directory were removed from `opengrc-prod` and `pve3`.

## Windows test laptop

A copy-paste procedure for building the fleetd MSI on `ocr-dev` (Docker
required) and installing it on a Windows test laptop from an elevated PowerShell
session is in [fleet-windows-enrollment.md](fleet-windows-enrollment.md). The
Windows MSI must be installed as administrator so the `Fleet osquery` service
runs as `LocalSystem`; the existing per-user endpoint DLP client is unaffected.
Replace the example hostname `RTX` and user `rob` with the test laptop values.

## Rollback

On the host, purge the package and stop the service:

```bash
systemctl disable --now orbit.service
dpkg --purge fleet-osquery
```

Then remove the host from Fleet if its history is no longer needed. Do not
delete the enrolment database or the global enroll secret without checking
other hosts.

## Follow-ups

- Pin the Fleet server image in the OpenCyberRange compose file; it currently
  uses `fleetdm/fleet:latest` even though the running version is 4.95.0.
- Enroll RTX with the Windows MSI using
  [fleet-windows-enrollment.md](fleet-windows-enrollment.md), then deploy the
  endpoint DLP agent through Fleet to complete the endpoint rollout; currently
  the only enrolled host is a Linux infrastructure container.

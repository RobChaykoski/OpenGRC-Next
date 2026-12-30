# Quick Fleet enrollment - Windows test laptop

Use this to enroll a Windows test laptop in Fleet. Replace the example hostname
`RTX` and user `rob` with the test laptop values. The existing endpoint DLP
client (`%LOCALAPPDATA%\OpenGRC\EndpointClient`) is a separate per-user install
and is not changed by this procedure.

| Item | Value |
|---|---|
| Fleet server | `https://fleet.swocts.com` (Fleet 4.95.0) |
| Fleet server host | `ocr-dev` (`172.16.16.44`), compose profile `endpoint` |
| Package builder | `fleetctl` v4.95.0, run on `ocr-dev` (Linux) with Docker |
| Package output | `fleet-osquery.msi` (x64) |
| Windows service | `Fleet osquery` (Orbit, runs as `LocalSystem`) |
| Install directory | `C:\Program Files\Orbit` |
| Orbit log | `C:\Windows\System32\config\systemprofile\AppData\Local\FleetDM\Orbit\Logs\orbit-osquery.log` |
| Enroll secret | Global Fleet secret, read into a root-only file on `ocr-dev`; never print, paste or commit it |

## 1. Build the MSI on `ocr-dev`

`fleetctl package --type=msi` needs Docker on Linux. Docker is already present
where the Fleet compose stack runs. Use the same v4.95.0 release and digest as
the Linux package in [fleet-enrollment.md](fleet-enrollment.md); do not mix a
different `fleetctl` version with the server.

```bash
cd /tmp
curl -fLO https://github.com/fleetdm/fleet/releases/download/fleet-v4.95.0/fleetctl_v4.95.0_linux_amd64.tar.gz
sha256sum fleetctl_v4.95.0_linux_amd64.tar.gz
# Expected: aa887d5c127b2a6a63882d46a7fd3bf2a489bef63e70edecd83e8a3eb9e3b155
tar xzf fleetctl_v4.95.0_linux_amd64.tar.gz
./fleetctl_v4.95.0_linux_amd64/fleetctl version
```

Retrieve the global enroll secret into an operator-only temporary file (do not
write it to shell history or a ticket):

```bash
install -d -m 700 /root-only
# Read the secret from Fleet's enroll_secrets table into /root-only/enroll-secret
# using your existing operator procedure; keep the file mode 600.
chmod 600 /root-only/enroll-secret
```

Build the package **without echoing the secret**. `fleetctl` embeds the secret in
the MSI:

```bash
umask 022
./fleetctl_v4.95.0_linux_amd64/fleetctl package --type=msi --arch=amd64 \
  --fleet-url=https://fleet.swocts.com \
  --enroll-secret="$(cat /root-only/enroll-secret)" \
  --outfile=/tmp/fleet-osquery.msi
chmod 600 /tmp/fleet-osquery.msi
sha256sum /tmp/fleet-osquery.msi
```

Transfer `/tmp/fleet-osquery.msi` to the test laptop over an admin-controlled
channel, for example to `C:\Users\<user>\Downloads\fleet-osquery.msi`, and record
the SHA-256 so it can be checked on the Windows side. Keep the MSI mode 600 on
Linux.

## 2. Install on the test laptop in an elevated PowerShell

Open **PowerShell as Administrator** (approve the UAC prompt). Confirm elevation:

```powershell
([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole(
  [Security.Principal.WindowsBuiltInRole]::Administrator
)
# Must return True
```

Verify the package hash matches the build host, then install:

```powershell
Get-FileHash "$env:USERPROFILE\Downloads\fleet-osquery.msi" -Algorithm SHA256

msiexec.exe /i "$env:USERPROFILE\Downloads\fleet-osquery.msi" /qn /norestart `
  /L*v "$env:USERPROFILE\Downloads\fleet-install.log"
```

If silent installation fails, rerun without `/qn` to see the installer UI (still
from the elevated session) and check `fleet-install.log`.

## 3. Verify locally

```powershell
Get-Service -Name "Fleet osquery" | Format-List Name,Status,StartType
# Expected: Status Running, StartType Automatic

$nodeKey = "C:\Program Files\Orbit\secret-orbit-node-key.txt"
(Test-Path $nodeKey) -and ((Get-Item $nodeKey).Length -gt 0)

Get-Content "C:\Windows\System32\config\systemprofile\AppData\Local\FleetDM\Orbit\Logs\orbit-osquery.log" -Tail 40
```

- `Status` should be `Running`. A stopped service usually means the install was
  not elevated or the network/TLS path to `fleet.swocts.com` failed.
- The node key should be present and non-empty. After enrollment Orbit moves the
  enroll secret into Windows Credential Manager and removes `secret.txt`; that is
  expected.
- The log should show successful enrollment and no repeated 401/403 or TLS errors.

## 4. Verify in Fleet and OpenGRC

1. Open `https://fleet.swocts.com` and sign in with **Authentik**. In **Hosts**,
   search for the test laptop hostname or serial number. Confirm the host is
   **Online**, platform **Windows**, and the OS/version and Orbit/osquery
   versions are populated (expected Orbit 1.65.0, osquery 5.24.1, matching the
   Linux package).
2. Re-run the infrastructure evidence audit on VM 1088 so `fleet-posture` picks
   up the new host. Confirm the `fleet-posture` post is accepted and the hosts
   total increases by one with a Windows host recorded. Re-run evidence
   validation and check the CM-2 `fleet-posture` rule stays **Effective** with
   both the Linux and Windows hosts counted.
3. Delete the MSI and install log from the test laptop after verification (the
   MSI contains the enroll secret). Delete `/tmp/fleet-osquery.msi`, the extracted
   `fleetctl` directory and `/root-only/enroll-secret` on `ocr-dev` once no
   further builds are pending.

## 5. Rollback

Uninstall from the test laptop (elevated PowerShell), or use **Settings > Apps**:

```powershell
msiexec.exe /x "$env:USERPROFILE\Downloads\fleet-osquery.msi" /qn /norestart
```

If the MSI has already been deleted, use **Settings > Apps** to uninstall Fleet;
if the service is left behind, remove it from an elevated prompt with
`sc.exe stop "Fleet osquery"` and `sc.exe delete "Fleet osquery"`.

Then remove the host from Fleet if its history is no longer needed. Do not
rotate or delete the global enroll secret unless the MSI was exposed or no other
hosts depend on it; rotate the secret if an unencrypted MSI copy left your
control.

## Notes and limits

- Do not enroll from the per-user session: the Fleet MSI must be installed with
  administrator rights so the `Fleet osquery` service runs as `LocalSystem`.
- Keep the enroll secret out of command output, screenshots, tickets and git.
  `fleetctl package` takes the secret as an argument; pass it via the root-only
  file substitution shown above and clear shell history if your session logs
  arguments.
- This document covers Fleet host enrollment only. Endpoint DLP rollout is a
  separate workflow; see `docs/integrations/endpoint-dlp.md`.

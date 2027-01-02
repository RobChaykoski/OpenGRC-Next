# WINDET-01 isolated lab build and test runbook

Status: **built 2 January 2027** — `LAB-SVC-01` (VM 1095, `10.255.255.20`) and
`LAB-SENSOR-01` (VM 1096, `10.255.255.30`) are deployed on `pve3` with baseline
snapshots `lab-svc-baseline` and `lab-sensor-baseline`; provisioning scripts
ran cleanly and post-reboot services were verified. No detonation test has
been run against `WINDET-01` yet. They accompany the chamber design in
[`../../windows-detonation-chamber.md`](../../windows-detonation-chamber.md) and
the validation programme in
[`../../open-detection/behavioural-validation-plan.md`](../../open-detection/behavioural-validation-plan.md).

The scripts standardise the isolated lab service (`LAB-SVC-01`), sensor
(`LAB-SENSOR-01`) and the five remaining Windows behaviours without adding a
route to the production LAN. Nothing here submits evidence automatically: raw
logs, command lines, PCAP, paths and payloads stay in the lab; only the
metadata-only templates in `validation-templates/` may be submitted after a
reviewed run.

## Safety invariants

1. The only network for lab guests is `vmbr1` (no physical uplink, no host IP).
   Never add `vmbr0`, a second production NIC, host shares, USB passthrough or
   host PCI devices to a lab VM.
2. Lab guests have **no default IPv4 route**. The service/sensor scripts refuse
   to apply if a default route exists or if any global IPv4 address is outside
   `10.255.255.0/24`.
3. The Windows test runner refuses to run unless the host is named `WINDET-*`,
   not domain-joined, elevated, has no default route, and an operator-created
   `C:\windet\lab-authorized.txt` approval marker exists.
4. Every dissection runs from a disposable snapshot or clone, never from the
   pristine `clean-baseline` snapshot and never on RTX or a production VM.
5. No production credentials or real data. The SMB password generated on the
   lab service is synthetic and stored only root-readable on the lab VM; do not
   copy it into OpenGRC or the repo.
6. Evidence to OpenGRC is metadata only (`opengrc.behaviour-detection-validation/v1`).

## Addressing and VM shape

| Guest | VMID | Address | Role |
|---|---|---|---|
| `WINDET-01` | 1094 (existing) | `10.255.255.10/24` | Windows 11 Eval detonation target |
| `LAB-SVC-01` | **1095** | `10.255.255.20/24` | DNS wildcard + HTTP/HTTPS + SMB sink |
| `LAB-SENSOR-01` | **1096** | `10.255.255.30/24` | Packet capture (tcpdump ring, optional Suricata) |

- Debian 13 genericcloud image (`debian-13-genericcloud-amd64.qcow2`, SHA-512
  `d5a0d84ba45c52a6c0a670c7a306bf3550ede93855e9a0dad2a995931328333b6344053af9e1fc0ccc215c6435b88ccbf88ec7122764eb2e00c2c0976d510873`),
  1 vCPU, 1 GiB RAM, 8 GiB (service) / 10 GiB (sensor) thin disk on `Data`,
  one virtio NIC on `vmbr1`, `firewall=1`, `onboot=0`, excluded from the
  nightly backup job.
- No gateway and no DHCP in the lab. Static IPs only; cloud-init sets the
  nameserver to `10.255.255.20` (the lab DNS sink).
- Access to the guests for management is via `qm guest exec <vmid> -- ...` on
  `pve3` (qemu-guest-agent installed from the offline bundle); console
  credentials are root-only on `pve3` at `/root/lab-svc-01-credentials.txt`
  and `/root/lab-sensor-01-credentials.txt`.

## Built state (2 January 2027)

- **`LAB-SVC-01` (1095)**: provisioned with the offline bundle; dnsmasq
  wildcard sink on `10.255.255.20:53`, nginx HTTP/HTTPS sink on `:80`/`:443`,
  Samba share `\\10.255.255.20\windet-lab` (synthetic `WINDETLAB\labuser`,
  credential root-only inside the VM at `/etc/windet-lab/smb-credentials.txt`),
  nftables default-deny `inet windet_lab`, no default route. Snapshot
  `lab-svc-baseline`.
- **`LAB-SENSOR-01` (1096)**: provisioned with the offline bundle; tcpdump
  `windet-capture.service` ring (`-U -C 128 -W 16` in
  `/var/log/windet-lab/pcap/`), nftables default-deny, no default route.
  Snapshot `lab-sensor-baseline`.
- **Isolation verification**: `verify-isolation.sh --vm 1094 --vm 1095 --vm
  1096` reports **PASS** (both lab VMs only on `vmbr1`, no host IP, no backup
  job membership).
- **Offline build**: bundles generated on `pve3` with
  `build-offline-bundle.sh` using an empty dpkg status (215 svc debs / 91
  sensor debs, including `qemu-guest-agent`); ISOs on `pve3`:
  `/var/lib/vz/template/iso/windet-lab-svc.iso` (78M) and
  `windet-lab-sensor.iso` (29M). Cloud-init snippets live in
  `/var/lib/vz/snippets/lab-{svc,sensor}-01-user-data.yaml` (mode 600) and
  `local` storage gained `snippets` content (backup
  `/root/storage.cfg.bak-before-windet-snippets-20270102`). The ISOs were
  detached before the baseline snapshots.
- **Verified after reboot**: static IPs/no default route, dnsmasq wildcard
  answer `anything.windet.test -> 10.255.255.20`, HTTP/HTTPS sink response
  `windet-lab-sink`, SMB listening on `:445`, sensor capture active; DNS
  wildcard query from the sensor returns `10.255.255.20` and the sensor pcap
  file records traffic.
- **Automation**: `windet-lab` is deployed on `pve3` as
  `/usr/local/sbin/windet-lab` (source `tools/windet/windet_lab.py`; operator
  guide `tools/windet/README.md`). Commands: `menu`, `status`, `scenarios`,
  `smoke`, `run <T1490|T1070.001|T1562.001|T1041|T1021.002>`, `restore`,
  `promote-baseline`, `attach-tools`. It automates snapshots, link, mirror,
  guest network config, runner upload, result capture and rollback, but stops
  for **human verification** before recording any result and never submits
  OpenGRC evidence automatically. The combined `WINDET_TOOLS` ISO
  (`/var/lib/vz/template/iso/windet-tools.iso`, attached as `ide2`) contains
  `install-agent.cmd` (one-time virtio-serial + QEMU guest agent bootstrap),
  `run-smoke.cmd`, and scripts. Current WINDET baseline is still
  `clean-baseline` without the guest agent; after one-time install and verified
  smoke test, `promote-baseline` creates `automation-baseline` for full
  host-side automation.
- **Packet mirror**: a three-VM bridge does not deliver unicast between
  WINDET and LAB-SVC to a third VM. `lab-mirror.sh` (installed on `pve3` as
  `/usr/local/sbin/windet-lab-mirror.sh`) attaches a tc ingress mirror from
  each lab source port (`fwpr1095p0`, and `fwpr1094p0` when WINDET runs) to the
  sensor tap (`tap1096i0`). Run it after starting the VMs:
  `windet-lab-mirror.sh up --vm 1094 --vm 1095 --sensor 1096` and check
  `status`. Filters are removed on VM stop and must be re-applied per window.
  A temporary veth/HTTP peer test confirmed mirrored packets reach the sensor
  pcap.

## Build sequence

### 1. Create `LAB-SVC-01` and `LAB-SENSOR-01` on `vmbr1`

Create both as isolated VMs with a single NIC on `vmbr1` (mirroring the
`WINDET-01` settings in the chamber design). Keep them out of the nightly
backup job. Lab guests need packages but have no uplink, so build an offline
package ISO first.

On a Debian 13 host with internet access (for example `pve3`) or in a fresh
`debian:13` container from the repository root:

```bash
bash docs/operations/windows-detonation/lab/build-offline-bundle.sh svc out/svc
bash docs/operations/windows-detonation/lab/build-offline-bundle.sh sensor out/sensor

# Copy the role script into the bundle root, then make one ISO per role
cp docs/operations/windows-detonation/lab/provision-lab-svc.sh out/svc/
cp docs/operations/windows-detonation/lab/provision-lab-sensor.sh out/sensor/
genisoimage -o windet-lab-svc.iso -V WINDET_LAB_SVC -J -R out/svc
genisoimage -o windet-lab-sensor.iso -V WINDET_LAB_SENSOR -J -R out/sensor
```

`build-offline-bundle.sh` solves dependencies against an empty dpkg status, so
it works on a populated Debian 13 host as well as a container and downloads
only one side of package alternatives.

Copy the ISOs to the NAS folder used by the `WinDetISO` storage on `pve3`
(`/mnt/pve/Backup_Share/ISOs/windows-detonation/`), attach each read-only as a
CD-ROM during first boot, install the packages, then detach the ISO:

```bash
# inside the Debian guest, as root, after mounting /dev/sr0 at /mnt
dpkg -i /mnt/*.deb

# on pve3
qm set <LAB_VMID> --ide2 none,media=cdrom
```

### 2. Configure static lab networking inside each Debian guest

Use one of the following and verify there is no default route and no address
outside `10.255.255.0/24`:

```bash
# systemd-networkd (cloud image) - /etc/systemd/network/10-lab.network
[Match]
Name=eth0
[Network]
Address=10.255.255.20/24
LinkLocalAddressing=no
IPv6AcceptRA=no

# or ifupdown - /etc/network/interfaces
auto eth0
iface eth0 inet static
    address 10.255.255.20/24
```

Use `.20` for `LAB-SVC-01` and `.30` for `LAB-SENSOR-01`. Do not configure a
gateway. Confirm with `ip -4 addr` and `ip -4 route show default` (must be
empty).

### 3. Provision the lab service and sensor

Copy the scripts from this folder into the guests (for example through a
read-only virtual media ISO), then run them first without `--apply` to see the
plan. They refuse to run if an interface has a default route or a non-lab
address.

```bash
# LAB-SVC-01, as root
sudo ./provision-lab-svc.sh            # dry run / checks
sudo ./provision-lab-svc.sh --apply

# LAB-SENSOR-01, as root
sudo ./provision-lab-sensor.sh         # dry run / checks
sudo ./provision-lab-sensor.sh --apply
```

`provision-lab-svc.sh --apply` configures:

- dnsmasq on `10.255.255.20`, wildcard A answers to the lab service, query log
  at `/var/log/windet-lab/dns.log`;
- nginx sink on `:80` and `:443` (self-signed) with metadata access logging;
- standalone Samba share `\\10.255.255.20\windet-lab`, synthetic user
  `WINDETLAB\labuser`, synthetic sample data only, credentials root-only at
  `/etc/windet-lab/smb-credentials.txt`;
- default-deny nftables (input/output/forward) allowing only loopback,
  established traffic and `10.255.255.0/24` to the lab service ports;
- `net.ipv4.ip_forward=0` and log rotation.

`provision-lab-sensor.sh --apply` configures:

- a `windet-capture` systemd unit running tcpdump on the lab interface with a
  16 × 128 MiB ring in `/var/log/windet-lab/pcap/`;
- the same default-deny nftables policy and `ip_forward=0`;
- an optional note if Suricata/Zeek is already installed (not installed by the
  script; add it from the offline bundle if approved and needed).

Snapshot both guests after provisioning (`lab-svc-baseline`,
`lab-sensor-baseline`).

### 4. Enable the isolated link for a run window

Only when the three guests are ready, bring `WINDET-01` onto the lab segment
and set its static address from the Proxmox console (elevated PowerShell):

```powershell
$adapter = Get-NetAdapter -Physical | Where-Object Status -eq 'Up' | Select-Object -First 1
New-NetIPAddress -InterfaceIndex $adapter.ifIndex -IPAddress 10.255.255.10 -PrefixLength 24
Get-NetRoute -AddressFamily IPv4 -DestinationPrefix 0.0.0.0/0   # must be empty
```

On `pve3`, enable the link without changing the MAC or bridge:

```bash
qm set 1094 --net0 e1000=BC:24:11:DE:70:01,bridge=vmbr1,firewall=1
```

After the window, restore the baseline link state:

```bash
qm set 1094 --net0 e1000=BC:24:11:DE:70:01,bridge=vmbr1,firewall=1,link_down=1
```

Verify isolation before every run on `pve3`:

```bash
sudo ./verify-isolation.sh --vm 1094 --vm <LAB_SVC_VMID> --vm <LAB_SENSOR_VMID>
```

It fails on a non-`vmbr1` NIC, a physical uplink port on `vmbr1`, a host IP on
`vmbr1`, host shares/USB/host-PCI passthrough, or a lab VMID present in the
nightly backup job.

## Telemetry path (open decision)

The current boundary is **no Wazuh forwarding from `vmbr1`**. Central WEF
forwarding and a routed collector path are open items; do not add a route to
the production LAN for a lab run. Practical options, in order of least change:

1. **Offline collection (default for first runs):** Windows event logs and
   Sysmon/4688/4104 are captured locally in the disposable guest; the sensor
   captures PCAP on `vmbr1`. After the run, extract only counts/timings/rule
   identifiers on the lab side (or via a read-only ISO) and fill the
   metadata-only template. Do not copy raw logs into OpenGRC.
2. **Approved dedicated forwarding:** later, if a default-deny path to the
   Wazuh manager is approved, add a dedicated lab collector/gateway with
   explicit firewall approval and its own credentials; `install-wazuh-agent.ps1`
   exists but must not be pointed at production until that decision is recorded.
3. **Local sensor IDS (optional):** Suricata/Zeek on `LAB-SENSOR-01` can give
   network detections without any production path; install only from the
   offline bundle after review.

## Behaviour tests

Run each test in a **fresh revert of `clean-baseline` plus a run snapshot**.
Create the approval marker once in the run snapshot (not in the pristine
baseline), for example:

```powershell
Set-Content -Path C:\windet\lab-authorized.txt -Value @'
WINDOW: 2027-01-03T01:00:00Z/2027-01-03T03:00:00Z
AUTHORIZATION: <change / BRC test reference>
SCOPE: WINDET-01 isolated detonation chamber only
'@
```

Then run the guarded runner from an elevated console:

| Test | Command | Expected telemetry | Detection state |
|---|---|---|---|
| T1490 Inhibit System Recovery | `.\Invoke-WindetLabTest.ps1 -Test T1490 -ConfirmIsolatedLab` | VSS shadow created then deleted; PowerShell 400/4104, Security 4688, Sysmon 1/11 | Wazuh rules 110422/110425/110426 exist; validate when logs reach a manager |
| T1070.001 Clear Windows Event Logs | `.\Invoke-WindetLabTest.ps1 -Test T1070.001 -ConfirmIsolatedLab` | Security event 1102 after `wevtutil cl Security` | No validated rule yet — first run is baseline evidence; remote forwarding/sensor capture must be active before clearing |
| T1562.001 Impair Defenses | `.\Invoke-WindetLabTest.ps1 -Test T1562.001 -ConfirmIsolatedLab` | Print Spooler stopped and set disabled; System 7036/7040; service state | No validated rule yet — baseline evidence |
| T1041 Exfiltration Over C2 Channel | `.\Invoke-WindetLabTest.ps1 -Test T1041 -ConfirmIsolatedLab` | HTTP POST synthetic marker to `10.255.255.20/exfil` plus DNS query; sensor DNS/HTTP PCAP; Sysmon 3 if enabled | No validated rule yet (egress rule 110420/OPNsense path not exercised) |
| T1021.002 SMB/Admin Shares | `.\Invoke-WindetLabTest.ps1 -Test T1021.002 -ConfirmIsolatedLab` | SMB session/listing on `\\10.255.255.20\windet-lab`; Security 4624 type 3 / 5140; sensor SMB traffic | Cross-platform correlation not yet built — baseline evidence |

The runner writes a local metadata-only result JSON under `C:\windet\results\`
(test id, UTC timestamps, counts/booleans, no raw commands or paths). It
refuses to run unless the isolation guards pass and the lab service is
reachable for network tests. `T1021.002` prompts for the synthetic SMB
credential from `/etc/windet-lab/smb-credentials.txt` on `LAB-SVC-01`; do not
put that password on a command line or in the repo.

### Recording a result in OpenGRC

1. Copy the matching template from `validation-templates/`, replace
   `executedAt` with the run UTC time and update `telemetry.observedSources`,
   `telemetry.context`, `detection`, `investigation` and `evidence` from the
   reviewed run. Keep raw logs/paths/commands out.
2. Validate it with the existing submitter (no config or token needed):

   ```bash
   python3 docs/operations/open-detection/submit_behaviour_validation.py \
     <filled-template>.json --dry-run
   ```

3. Submit from the Wazuh/host producer with a client-bound `evidence.write`
   token only after review, as in
   `docs/operations/open-detection/behavioural-validation-plan.md`.

Keep `detection.result` as `unknown` until the telemetry is actually reviewed;
use `missed` only when the expected detection was active and did not fire.

### Restore / cleanup

```bash
# on pve3 after the run (adjust VMID/snapshot names)
qm rollback 1094 clean-baseline
qm delsnapshot 1094 pre-<test> --force   # if a run snapshot was created
qm set 1094 --net0 e1000=BC:24:11:DE:70:01,bridge=vmbr1,firewall=1,link_down=1
```

The `Data` thin pool was about 63% used after the baseline snapshot; delete run
snapshots promptly and export any scrubbed artefacts to the NAS rather than
filling the pool.

## Files

| File | Purpose |
|---|---|
| `verify-isolation.sh` | Read-only Proxmox-side check for lab VM config, bridge uplink/IP and backup-job exclusion |
| `build-offline-bundle.sh` | Build a Debian 13 `.deb` bundle for the service or sensor roles |
| `provision-lab-svc.sh` | Configure dnsmasq, nginx sink, Samba sink, nftables and logging inside `LAB-SVC-01` |
| `provision-lab-sensor.sh` | Configure tcpdump ring capture, nftables and logging inside `LAB-SENSOR-01` |
| `lab-mirror.sh` | Proxmox-side tc ingress mirror from lab VM ports to the sensor tap for each run window |
| `Invoke-WindetLabTest.ps1` | Guarded, metadata-only Windows test runner for T1490/T1070.001/T1562.001/T1041/T1021.002 |
| `validation-templates/` | Pending metadata-only `opengrc.behaviour-detection-validation/v1` templates with field notes |

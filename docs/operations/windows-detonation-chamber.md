# Windows detonation chamber and cyber range lab design

Status: first isolated Windows guest deployed, booted and snapshotted on `pve3`
on 2 January 2027 (VMID **1094**, `WINDET-01`; snapshot **`clean-baseline`**).
Trial evaluation media and tooling are stored on the Unraid NAS at
`172.16.16.8`.

## Purpose

The detonation chamber is a disposable, isolated Windows environment for:

- controlled malware / payload detonation and behavioural observation;
- completing Windows detection validation that must not run on the RTX
  workstation (T1490 successful-path, T1070.001, T1562.001, T1041,
  T1021.002 and related ATT&CK behaviours);
- rehearsing cyber range scenarios with Windows endpoints, synthetic services
  and local telemetry;
- testing future detection rules and response playbooks without touching
  production LAN services, user data or production credentials.

It is not a production endpoint and has no route to the production LAN. The
OpenGRC evidence boundary still applies: raw logs, command lines, payloads,
paths and sample artefacts stay in the lab/Wazuh; OpenGRC receives metadata
only.

## Placement decision

| Candidate | Assessment | Result |
|---|---|---|
| `pvectf` (`172.16.16.158`, separate Proxmox cluster) | The better physical isolation target for range labs | SSH with the configured `pvectf_ops_ed25519` key returned `Permission denied (publickey,password)`; not modified. Revisit if credentials/access are restored. |
| `pve` (`RCCMS-Proxmox` node 1) | 8 vCPU / 15.3 GiB RAM; limited headroom | Not chosen. |
| `pve3` (`172.16.16.98`, node 2) | 32 vCPU / 188 GiB RAM, enough free RAM and local thin storage; existing access; isolated bridge can be created locally | **Used** for the first guest, with a dedicated internal-only bridge and no production NIC. |

The VM is created on `pve3` in the existing `RCCMS-Proxmox` cluster, but its
only network interface is attached to the new **`vmbr1`** bridge which has no
physical ports and no host IP address.

## VM inventory

| Item | Value |
|---|---|
| Proxmox node / VMID | `pve3` / **1094** |
| Name | `WINDET-01` |
| OS media | Windows 11 Enterprise Evaluation **26H2** x64 EN-US, build `26300.9457` |
| Licence | 90-day Microsoft Evaluation (no product key required; reset by rebuilding from media, not by bypassing activation) |
| Resources | 4 vCPU (`host`), 8 GiB RAM (balloon disabled), 64 GiB `Data` thin disk, Q35, OVMF + Microsoft UEFI CA 2023, vTPM 2.0, Secure Boot pre-enrolled keys |
| Boot / firmware | EFI disk `Data:vm-1094-disk-0` (`ms-cert=2023k`), TPM state `Data:vm-1094-disk-1`, OS disk `Data:vm-1094-disk-2` |
| Network | `net0: e1000=BC:24:11:DE:70:01,bridge=vmbr1,firewall=1,link_down=1`; baseline link is down and interface is left on DHCP/no route. Target isolated static address when a lab service is attached: `10.255.255.10/24`, no gateway (the bootstrap warns when the link-down adapter refuses static configuration; set it in the lab when enabling the bridge) |
| Auto start | `onboot: 0` (manual start only; excluded from the nightly backup job's explicit VMID list) |
| Console | Proxmox noVNC/console; no production remote-access path |
| Credentials | Local admin `detonation`, random password rotated during bootstrap and stored root-only at `/root/windet-01-credentials.txt` on `pve3` (mode 600); never placed in OpenGRC |
| Initial snapshot | **`clean-baseline`** created 2027-01-02 00:38:40 UTC after unattended install, Sysmon/UAC bootstrap and clean shutdown |

The VM is deliberately **not** in the nightly `vzdump` job (`/etc/pve/jobs.cfg`
lists explicit VMIDs and does not include 1094). Detonation artefacts must not
flow into production backups; export only scrubbed metadata/evidence or
explicitly isolated lab snapshots.

`Data` is a shared LVM thin pool. After the baseline install and
`clean-baseline` snapshot it was about **63% used** (~50 GiB free). Snapshots
use copy-on-write blocks; monitor pool usage before creating extra clones or
snapshots, and keep long-term exports/backups on the NAS rather than filling
the pool.

## Storage on 172.16.16.8 (Unraid)

NAS path (SMB): `\\172.16.16.8\Backups\ISOs\windows-detonation\`
Proxmox path (NFS mount): `/mnt/pve/Backup_Share/ISOs/windows-detonation/`

| Path on NAS | Contents | SHA-256 |
|---|---|---|
| `template/iso/26300.9457.260913-1737.26h2_ge_release_svc_refresh_CLIENTENTERPRISEEVAL_OEMRET_x64FRE_en-us.iso` | Windows 11 Enterprise Evaluation 26H2 x64 EN-US | `bc3f24086ebadc94489066b5ad78089e2cf5c3491e90e790bb81a2b199c10e38` |
| `tools/virtio-win-0.1.302.iso` | VirtIO drivers (0.1.302, stable) | `303f7ae40dad495d6ae474fdc571df58958a4dbc5c37a522d80f9a203867949d` |
| `tools/Sysmon.zip` | Sysinternals Sysmon v15.31 | `7f9a33d68973834b02f0b37409aaf46f1d0b69e5f2ea3b1b5006b48b9da8660c` |
| `tools/sysmonconfig-export.xml` | SwiftOnSecurity Sysmon configuration | `055febc600e6d7448cdf3812307275912927a62b1f94d0d933b64b294bc87162` |
| `tools/wazuh-agent-4.14.12-1.msi` | Wazuh agent matching manager 4.14.12 | `771889b0e84b40cef96a4c68aa449ab383423f4950c876a74991fa5399da80ef` |

Windows ISO source:
`https://software-static.download.prss.microsoft.com/dbazure/26300.9457.260913-1737.26h2_ge_release_svc_refresh_CLIENTENTERPRISEEVAL_OEMRET_x64FRE_en-us.iso`
(official Microsoft evaluation media; SHA-256 matches Microsoft's published
verification value). VirtIO ISO is the official Fedora stable mirror
(`fedora-virt.repo.nfrance.com`, matching the published
`virtio-win-0.1.302.iso` hash).

Proxmox has a local-only directory storage **`WinDetISO`** pointing at
`/mnt/pve/Backup_Share/ISOs/windows-detonation` with content type `iso`
(`nodes pve3`, backup of `/etc/pve/storage.cfg` at
`/root/storage.cfg.bak-before-windet-iso-20270102`). The small `windet-media.iso`
(answer file + bootstrap tooling) is temporary, root-only on `pve3`
(`/var/lib/vz/template/iso/windet-media.iso`), and removed after installation;
the reusable tools remain on the NAS.

### Lab support guests (built 2 January 2027)

| Guest | VMID | Address | Role |
|---|---|---|---|
| `LAB-SVC-01` | 1095 | `10.255.255.20/24` | Debian 13 genericcloud; dnsmasq wildcard, nginx HTTP/HTTPS sink, Samba share, nftables default-deny; snapshot `lab-svc-baseline` |
| `LAB-SENSOR-01` | 1096 | `10.255.255.30/24` | Debian 13 genericcloud; tcpdump ring capture, nftables default-deny; snapshot `lab-sensor-baseline` |

Both are single-NIC on `vmbr1`, `onboot=0`, excluded from backups, and managed
via `qm guest exec` (qemu-guest-agent). Root-only console credentials are on
`pve3` at `/root/lab-svc-01-credentials.txt` and
`/root/lab-sensor-01-credentials.txt`. `verify-isolation.sh` passes for all
three VMs. Because a Linux bridge does not deliver third-party unicast to the
sensor, run `windet-lab-mirror.sh up --vm 1094 --vm 1095 --sensor 1096` on
`pve3` after starting the VMs (tc ingress mirror to sensor tap `tap1096i0`).
Details and offline-bundle/cloud-init notes are in
[`windows-detonation/lab/README.md`](windows-detonation/lab/README.md).

## Network isolation

```
                    pve3 (172.16.16.98)
   production LAN  vmbr0 ───────────── ... (NO physical/uplink path)
                                │
                         isolated vmbr1 (no ports, no host IP)
                                │
                    WINDET-01 10.255.255.10/24
                    (link_down baseline; no gateway)
```

- `vmbr1` is defined in `/etc/network/interfaces` with `bridge-ports none`,
  `bridge-stp off`, `bridge-fd 0`; backup
  `/root/interfaces.bak-before-windet-vmbr1-20270102`.
- Never add `eno1`/`vmbr0` as a port of `vmbr1`; never add a second NIC on
  `WINDET-01` attached to `vmbr0`.
- The baseline NIC is `link_down=1`. Enable it only when intentionally joining
  the isolated lab bridge; there is no DHCP/gateway on the bridge.
- Management is via Proxmox console/noVNC on the host; no RDP/WinRM is exposed
  to the production LAN.

## Trial licensing and lifecycle

- Evaluation licence: **90 days** from first activation/installation. No
  product key is required; do not use activation cracks or key bypasses.
- Snapshot `clean-baseline` is taken after installation and bootstrap. For a
  fresh chamber after expiry (or drift), revert to `clean-baseline`, or rebuild
  from the verified Windows evaluation ISO and tools on the NAS.
- Keep the base media and tool hashes in this document in sync with the NAS
  copies; re-verify hashes before rebuilding.

## Build and bootstrap automation

Reusable templates live in `docs/operations/windows-detonation/`:

- `Autounattend.xml.template` — Windows PE disk/partition layout, local admin
  `detonation`, auto-logon one time, first-logon bootstrap. The password
  placeholder is replaced only on the host into a root-only temporary file.
- `bootstrap.ps1` — runs offline from the temporary `WINDET_MEDIA` ISO:
  - copies tools to `C:\windet\tools`;
  - disables sleep/hibernation and Windows Update services, and attempts to
    set Defender real-time/behaviour/script/IOAV/cloud submission for the
    isolated detonation baseline. **Defender tamper protection logged an
    authorization warning** (`Attempted to perform an unauthorized operation`)
    on the final elevated bootstrap; do not assume Defender is disabled on the
    baseline. Verify/toggle it per detonation on a disposable snapshot if a
    test depends on payloads running past Defender;
  - enables 4688 process-creation auditing with command-line inclusion,
    PowerShell script-block logging, and enlarged Security/System/Application
    event logs;
  - installs Sysmon **15.31** with the SwiftOnSecurity configuration at
    `C:\Windows\Sysmon64.exe` / `SysmonDrv.sys` and a 512 MiB Sysmon
    operational log (re-running detects the service and skips reinstall);
  - attempts to assign isolated static `10.255.255.10/24` to the first physical
    NIC; on the link-down baseline it logs a DHCP/static policy warning and
    leaves the interface on DHCP, with no route;
  - stages the Wazuh agent MSI but does **not** enroll it on the isolated
    baseline;
  - writes `C:\windet\bootstrap.log` and `C:\windet\baseline-ready.txt`,
    restores UAC (`EnableLUA=1`), and shuts down.
- The unattended template temporarily sets `EnableLUA=0` in the `specialize`
  pass so the first-logon bootstrap runs elevated; `bootstrap.ps1` restores
  UAC before shutdown. The media ISO and answer file are temporary root-only
  artefacts on `pve3`, removed after installation.
- `install-wazuh-agent.ps1` — optional, operator-run after an approved
  isolated lab telemetry path exists (never on the production LAN).

### Building/replacing `WINDET-01`

1. Verify the NAS ISO/tool hashes above.
2. Create a VM with VMID next free after 1093, OVMF + vTPM 2.0 + Q35,
   `ms-cert=2023k` EFI disk, SATA OS disk on `Data` thin pool, `net0` on
   `vmbr1` with `link_down=1`, and `onboot=0`.
3. Attach Windows ISO as `ide2`; generate a temporary answer/tools ISO from
   the templates plus NAS tools as `ide3` with volume label `WINDET_MEDIA`.
4. Start and select the Windows DVD in the UEFI boot menu; unattended setup
   runs. Do not place secrets on the NAS; keep credentials root-only on `pve3`.
5. After the VM shuts down itself, remove both ISO devices (`ide2`, `ide3`),
   set `boot: order=sata0`, start once to confirm logon, shut down, and take a
   snapshot named `clean-baseline`. Remove the temporary answer ISO and
   `Autounattend.xml`; keep `/root/windet-01-credentials.txt` mode 600.

## Detonation workflow

1. **Verify isolation**: `qm config 1094` shows only `net0` on `vmbr1`; no
   `vmbr0` NIC and no mounted host shares.
2. **Prepare clean state**: revert to `clean-baseline`, then take a run
   snapshot (or full clone for parallel work). Never run from the pristine
   baseline without a pre-run snapshot.
3. **Deliver payload**: attach a read-only secondary ISO/virtual disk, or
   place test files in a fresh data disk. Never use shared folders, USB
   passthrough or production credentials.
4. **Run**: monitor through Proxmox console; capture Sysmon, Windows Event
   logs, PCAP/synthetic service logs as appropriate. Enable network only when
   the isolated lab service VM/sink is configured.
5. **Collect and preserve**: hash and store artefacts in the lab only; export
   counts/timings/decision metadata to OpenGRC as `behaviour-detection-validation`
   or the relevant evidence type. Raw command lines, paths, payloads and
   credentials stay in Wazuh/lab storage.
6. **Clean up**: power off, revert/destroy the run snapshot, remove attached
   payload media, confirm baseline state. For destructive tests, rebuild the
   clone rather than reusing a dirty guest.

## Cyber range lab design

```
Isolated lab bridge (vmbr1, no host IP, no uplink)
  ├── WINDET-01 (Windows 11 Eval, 10.255.255.10/24)  [victim/detonation]
  ├── LAB-SVC-01 (Linux, minimal; DHCP/DNS/HTTP/SMB sink, INetSim or equivalent)
  ├── LAB-SENSOR-01 (Linux; Suricata/Zeek/tcpdump, local log collector)
  └── (optional clone) WINDET-02 ... per scenario
```

- Each range lab gets its own isolated bridge or its own L2 segment/bridge
  with no physical uplink. Never attach lab VMs to `vmbr0`.
- `LAB-SVC-01` provides synthetic DNS/HTTP/HTTPS/SMB services and fake user
  data. It has one NIC on the lab bridge and no production route. Snapshot it
  before each lab.
- `LAB-SENSOR-01` provides packet capture and local log collection on the lab
  bridge. It has no production uplink. If Wazuh forwarding is approved later,
  route only to the Wazuh manager (`172.16.16.5:1514`) through a dedicated
  gateway with default-deny nftables, no forwarding and its own credentials;
  otherwise export logs offline from the isolated sensor.
- Cloning: create a Windows template or clone `WINDET-01` at
  `clean-baseline`; assign a new MAC and IP per clone; never reuse a capture
  disk across labs without cleaning. Convert one clone to a Proxmox template
  only after verification; keep the original stopped baseline unchanged.
- Scenario types supported: ATT&CK behaviours (T1490/T1070.001/T1562.001/
  T1041/T1021.002/T1059 etc.), malware detonation, Wazuh rule validation,
  SMB/HTTP sink egress observation, and response-playbook exercises. Map each
  scenario to OpenGRC controls and record metadata-only results in
  `behaviour-detection-validation`.
- Safety: default no uplink, default no shared folders/clipboard, no host USB,
  no production credentials or data; trial/licence expiry is enforced by
  rebuild; destructive tests only in clones, never on RTX or production VMs.
- Provisioning and test tooling: [`windows-detonation/lab/README.md`](windows-detonation/lab/README.md)
  holds the isolation verifier, offline bundle builder, `LAB-SVC-01` and
  `LAB-SENSOR-01` provisioning scripts, the guarded Windows test runner and
  metadata-only validation templates. Wazuh forwarding from `vmbr1` remains an
  open decision; first runs use offline collection.

## Verification log

- `pvectf` access attempt: SSH `Permission denied (publickey,password)` with
  `pvectf_ops_ed25519`; no change made.
- `pve3`: `vmbr1` created and verified (`bridge-ports none`, no IP).
- Windows ISO downloaded to NAS and SHA-256 verified against Microsoft's
  published EN-US 26H2 evaluation hash; VirtIO ISO SHA-256 verified; Sysmon and
  Wazuh agent MSI hashes recorded above.
- VM 1094 created with OVMF + vTPM 2.0 + `ms-cert=2023k`, Windows ISO on
  `WinDetISO` and temporary media ISO. Unattended install completed; Windows
  11 Enterprise Evaluation 26H2 booted to desktop and accepted the rotated
  local-admin password.
- Bootstrap verification: Sysmon v15.31 installed and started
  (`SysmonDrv` / `Sysmon64`); event log sizes and 4688/PowerShell logging
  configured; UAC restored to `EnableLUA=1`; startup wrapper removed; both ISO
  devices detached; `boot: order=sata0`; `net0` remains `link_down=1` on
  isolated `vmbr1`.
- Snapshot **`clean-baseline`** created at `2027-01-02 00:38:40` UTC. VM is
  stopped, `onboot=0`, and remains excluded from the nightly backup job.
- Known caveats recorded honestly: Defender real-time protection was not
  confirmed disabled (tamper-protection/authorization warning on the final
  elevated bootstrap); static IP assignment warned on the link-down adapter and
  is left DHCP/no route; no Wazuh agent was enrolled. Use disposable
  clones/snapshots for each detonation and set up the isolated lab
  service/network explicitly.

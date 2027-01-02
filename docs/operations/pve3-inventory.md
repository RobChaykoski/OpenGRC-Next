# pve3 guest notes

Proxmox node `pve3` is `172.16.16.98`; `ssh pve3` is configured on the
workstation with `~/.ssh/pve3_ops_ed25519`.

**Proxmox VM names are not reliable for application identity.** The current
confusing mapping is:

| VMID | Proxmox name | Actual role |
|---|---|---|
| 1039 | `OpenCyberRange` | **OpenEMR** (misleading Proxmox name) |
| 1041 | `OCR` | **OpenCyberRange** |
| 1044 | `OCR-v2` | **OpenCyberRange** |

Other guests touched in the 14 December 2026 storage cleanup:

| VMID | Proxmox name | Role / storage |
|---|---|---|
| 1088 | `OpenAEV` | OpenGRC pilot; disk on `SlowContainers` |
| 1029 | `PatchMon` | PatchMon; disk moved to `SlowContainers` on 28 Dec 2026 |
| 111 | `NGXPM` | Nginx Proxy Manager / HAProxy; rootfs moved to `SlowContainers` on 28 Dec 2026 |
| 1091 | `OpenMetadata` | OpenMetadata catalog (`172.16.16.89`); disk on `FasterContainers` (OpenSearch needs it) |
| 1010 | `nextcloud-vm` | Nextcloud root disk on `SlowContainers`; stale unused 200 GiB disk on `FasterContainers` removed 28 Dec 2026 |
| 103 | `LabShock` | stopped; remaining VM disk on `Data` thin pool |
| 1094 | `WINDET-01` | Windows 11 Enterprise Evaluation 26H2 detonation chamber (trial); isolated `vmbr1` only, `onboot=0`, excluded from nightly backup job; see `windows-detonation-chamber.md` |
| 1095 | `LAB-SVC-01` | WINDET lab service sink (Debian 13, `10.255.255.20/24` on `vmbr1`, snapshot `lab-svc-baseline`); isolated lab only, `onboot=0`, excluded from backups |
| 1096 | `LAB-SENSOR-01` | WINDET lab packet capture sensor (Debian 13, `10.255.255.30/24` on `vmbr1`, snapshot `lab-sensor-baseline`); isolated lab only, `onboot=0`, excluded from backups |

After the 28 Dec 2026 storage cleanup, `FasterContainers` dropped from 92.25%
to 64.53% used; `SlowContainers` is 56.55% used. Remaining guests on
`FasterContainers` are `OCR` (production), `Wazuh-Internal` (indexing),
`Immich` (media/DB/ML), `OpenMetadata` (OpenSearch) and Nextcloud's small EFI
and seed disks.

Do not assume a VM's workload from its Proxmox name. Confirm with the owner or
the guest itself before restarting or changing a guest.

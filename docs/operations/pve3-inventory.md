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
| 1029 | `PatchMon` | PatchMon; disk on `FasterContainers` |
| 1091 | `OpenMetadata` | OpenMetadata catalog (`172.16.16.89`); disk on `FasterContainers` |
| 103 | `LabShock` | stopped; remaining VM disk on `Data` thin pool |

Do not assume a VM's workload from its Proxmox name. Confirm with the owner or
the guest itself before restarting or changing a guest.

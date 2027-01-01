# Recovery host rebuild runbook (isolated backup/DR node)

Status: **build instructions for the rebuilt standalone Proxmox host**.
Purpose: implement Option B (immutable/offline second copy) from
[`backup-protection-plan.md`](backup-protection-plan.md) and close the
`backup.tamperProtected=false` gap in SI-4 rule 45 v3.

This host is **not** a replacement firewall and **not** a production cluster
member. Proxmox is a hypervisor; OPNsense stays the firewall.

## Target role

- Standalone **Proxmox VE 9.x** host, not joined to the `pve`/`pve3` cluster.
- Suggested hostname: `recovery1.swocts.com` (explicit role; do not reuse a
  misleading name such as `pvectf` for a new role).
- Static LAN IP in the existing `172.16.16.0/24` range; reserve it outside
  DHCP and tell the operator the address.
- Internal DNS only via TechDNS1/2. **No public DNS/Cloudflare record, no NPM
  proxy host and no port forwarding.**
- Management access from the LAN only:
  - Proxmox web UI `8006/tcp` and SSH `22/tcp` from `172.16.16.0/24`;
  - no unbounded outbound internet; allow only time/DNS and the planned
    pull path to `pve3` (`172.16.16.98:22`).
- Wipe/reinstall from scratch. Do not restore old VMs, old OPNsense/firewall
  configuration or old data from this hardware.
- Keep it separate from production: do not store production secrets or
  credentials on this host before the clean rebuild is complete.

## Hardware and storage

- Proxmox VE 9.x on mirrored system storage where possible (ZFS mirror or
  hardware RAID), or a clean single-disk install for a lab-grade recovery
  host.
- Dedicated backup storage/dataset at `/srv/recovery-backups` with at least
  **100 GB free** (current primary restic repository is about 17 GB; this
  leaves room for copy, verification and retention).
- Full-disk encryption is optional; restic already encrypts repository
  contents client-side. If physical theft is a concern, use encrypted disks
  and record the recovery key in OpenBao/offline storage, never in this doc.
- One clean VM on the host for the backup target:

| Setting | Value |
|---|---|
| VM name | `backup-target` |
| OS | Debian 13 or Ubuntu 24.04 LTS minimal |
| vCPU / RAM | 2 vCPU / 2 GB |
| System disk | 20 GB |
| Data disk | 100 GB+ **ext4 or xfs** mounted at `/srv/recovery-backups` (immutable flags require `chattr` support; do not use ZFS inside the VM for this directory) |
| Guest agent | `qemu-guest-agent` enabled |
| Services | `openssh-server`, `restic`, `rsync`, `curl`, `ca-certificates`, `sudo`, time sync only |

Do not install Docker or application services in this VM. It is a recovery
target, not an application host.

## Prepared target scripts (in this repository)

| File | Purpose |
|---|---|
| [`recovery-target-pull.sh`](recovery-target-pull.sh) | Runs as root on `backup-target`: pulls the primary restic repository read-only from pve3 into a staging directory, verifies snapshots with `restic check`, writes a `.recovery-verified` marker, freezes files/directories with `chattr +i`, renames to `protected/restic-<timestamp>`, and rotates old protected copies. |
| [`recovery-protection-probe.sh`](recovery-protection-probe.sh) | Read-only forced-command SSH probe on `backup-target`: returns booleans/timestamps for the newest verified immutable copy (`tamperProtected=true` only when marker, snapshot count, immutability, copy count and age all pass). |
| [`swocts-recovery-pull.service`](swocts-recovery-pull.service) / [`swocts-recovery-pull.timer`](swocts-recovery-pull.timer) | Daily pull at 06:30 UTC (after the primary backup window, persistent timer). |
| [`recovery-target.env.example`](recovery-target.env.example) | Placeholder config for `/etc/swocts/recovery-target.env` (root mode 600). |

Install paths on `backup-target` once the host is online:

- `/usr/local/sbin/swocts-recovery-pull` (root, mode 700)
- `/usr/local/sbin/recovery-protection-probe` (root, mode 755; forced SSH
  command allowed from the Wazuh manager `172.16.16.5` only)
- `/etc/swocts/recovery-target.env` (root, mode 600)
- `/etc/swocts/recovery-primary-password` (existing restic password copied
  from the backup client/OpenBao at deployment time; never in git)
- `/etc/swocts/recovery-pull_ed25519` (read-only pull key on the recovery
  target) and a matching restricted read-only account/key on pve3
  (`resticpull`, limited to reading `/srv/lab-backups/restic-repo`; do not
  reuse the admin backup key)
- `/etc/systemd/system/swocts-recovery-pull.service` and `.timer`; enable with
  `systemctl enable --now swocts-recovery-pull.timer`

## Build checklist

1. **Wipe and install Proxmox VE 9.x standalone**
   - Update firmware/BIOS, enable virtualisation, wipe old disks.
   - Install Proxmox VE 9.x, set hostname `recovery1.swocts.com`, static LAN
     IP and the normal LAN gateway/DNS.
   - Do not join the existing Proxmox cluster.
   - Apply updates and reboot; confirm `pveversion` and clean storage health.

2. **Lock down the host**
   - Keep the Proxmox web UI on LAN only; no public DNS or NPM entry.
   - SSH key-only authentication for the operator account; no shared root
     password in chat/email.
   - Create a non-root admin user (for example `ops`) with `sudo`, or
     authorize root key-only, using an existing operator key such as
     `~/.ssh/pvectf_ops_ed25519.pub` or a newly generated `recovery_ops` key.
   - Remove any stale known-host entry on the workstation after rebuild.
   - Confirm `chrony`/time sync and automatic security updates.

3. **Create the `backup-target` VM**
   - Create the VM with the table settings above and a clean Debian/Ubuntu
     image.
   - Attach the 100 GB+ data disk and mount it at `/srv/recovery-backups`
     (persistent in `/etc/fstab`).
   - Install/start `qemu-guest-agent` in the VM.
   - Create an SSH key-only admin account with `sudo`; authorize the same
     operator key for us.
   - Allow the VM outbound SSH to `172.16.16.98` only for the later restic
     pull; block inbound from production hosts.

4. **Confirm clean state before handoff**
   - `lsblk`/`df -h /srv/recovery-backups` shows the expected capacity.
   - `pveversion`, hostname and IP are recorded in the handoff message.
   - Open ports are limited to SSH/Proxmox management from LAN.
   - No old VMs, firewall rules, cloud-init secrets or application data are
     present.

## Information to provide to the operator/assistant

Send in the handoff message (never send private keys or passwords):

- New host IP and hostname.
- Proxmox VE version and disk/storage sizes.
- Whether `backup-target` VM already exists (or leave it for the next step).
- Which SSH public key is authorized for the admin/root account.
- Any out-of-band console/IPMI method if available.

## What happens next (after access)

1. Verify isolation, patching, time sync and access.
2. Configure/verify `backup-target` and `/srv/recovery-backups` (ext4/xfs data
   disk; `chattr +i` must work).
3. Install the prepared scripts/units from this repository; create the
   read-only `resticpull` account/key on pve3 and copy the restic password to
   `backup-target` as root-only mode 600. Keep the production side unable to
   write to or delete the recovery target.
4. Run `swocts-recovery-pull.service` manually; it pulls the existing restic
   repository from `pve3` read-only, verifies `restic check` and snapshots,
   freezes the completed copy with `chattr +i`, and retains two protected
   copies by default. Production hosts never get a write path into this copy.
5. Run a restore drill from the newest protected copy (`restic restore` of a
   sample snapshot to a temporary directory) and record checksums and age.
6. Install `recovery-protection-probe` as a forced-command SSH key from the
   Wazuh manager (`from="172.16.16.5"`), point the producer's
   `tamper_probe_host`/key at `backup-target`, and verify `--dry-run` shows
   `tamperProtected=true`. The probe measures the immutable/verified copy
   (`protectedCopies`, `newestProtectedAgeHours`, `verified`), never a
   hardcoded value.
7. Re-run `opengrc:evidence:validate`; SI-4 rule 45 v3 should pass only when
   both `restoreVerified` and `tamperProtected` are measured true.

## Rollback and safety

- Keep the primary `pve3` restic repository untouched during setup.
- If the new host is not ready, ignore it; SI-4 remains honestly Failed on
  `backup.tamperProtected=false`.
- Removing the recovery host later means removing only its pull/rotation
  job and probe configuration; do not delete the primary repository.
- Never change the probe to return `true` without a real protected copy
  existing and passing a restore check.

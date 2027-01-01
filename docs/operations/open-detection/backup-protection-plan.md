# Backup tamper-protection implementation plan (proposal)

Status: **proposal only - no backup repository or schedule changes made.**
Current live posture: `backup.tamperProtected=false`; SI-4 rule 45 v3 fails
only on that assertion. `backup.restoreVerified=true` (weekly restic check +
restore checksum drill, 35/35 checksums, 0 gzip failures).

## Current state

- Backup client runs on CT 150 and pushes restic snapshots via SFTP to
  `sftp:resticbackup@172.16.16.98:/srv/lab-backups/restic-repo` on pve3.
- pve3 `/srv/lab-backups` is a writable ext4 mount; the repository is owned by
  `resticbackup` and has no immutable/append-only flag (`lsattr` shows neither
  `i` nor `a`). A compromised CT 150 or an admin with the repository password
  can delete snapshots.
- Producer probe: `/usr/local/sbin/restic-protection-probe` checks the
  repository for read-only mount, immutable flag or append-only flag and
  returns booleans only; currently `false`.
- Scheduled verification: `lab-backup-verify.timer` on CT 150 runs restic check
  and restore checksum drill; lab-status metrics
  `lab_secondary_backup_verified_*` feed `restoreVerified`.

## Options

| Option | How protection works | Pros | Costs / risks |
|---|---|---|---|
| A. Restic REST server append-only | Replace SFTP repository with `rest-server` (MIT) using `--append-only`; a separate non-append-only credential is used only for `restic forget --prune` under a reviewed run | Standard restic feature; append-only prevents client-side delete/overwrite; continuous snapshots | New service/port/certificate; migrate existing repo or start new repo; prune credential must stay offline/controlled; verify restic client supports rest-server protocol and rollback |
| B. Immutable/offline second copy | Periodic `restic copy` to a second repository or removable/offline target; target files set immutable (`chattr +i`) or mounted read-only; rotation requires explicit admin unlock | Survives deletion/ransomware of primary repo; clear recovery copy | Copy window/capacity; rotation needs human unlock or offline swap; need verify restore from immutable copy and track metric |
| C. Read-only/offline copy | Snapshot the restic repository to offline media or a read-only export after each backup, with no network path from backup client | Strongest ransomware isolation | Manual handling/rotation; capacity and operational effort; automation harder (drive/media presence) |
| D. Filesystem-only flags on primary repo | `chattr +i`/`+a` on primary repo path | No new service | Restic still needs to create/rename/delete locks and prune files; likely breaks backup/forget and is not a realistic complete protection by itself |

## Recommended starting point

Implement **A (restic REST server append-only)** if we want continuous
automatic protection, with **B** as a periodic offline copy if capacity allows.
If minimising moving parts is preferred, implement **B** on its own first: a
separate immutable copy is easier to validate and gives an honest
`tamperProtected=true` only once the copy is verified. The isolated recovery
host rebuild instructions for this path are in
[`recovery-host-rebuild.md`](recovery-host-rebuild.md).

No option should be enabled by changing the probe output; the probe must measure
the real repository control and SI-4 should stay Failed until it passes.

## Implementation steps (Option A)

1. Decide host/port/TLS for `rest-server` (prefer dedicated port on pve3 or a
   separate management host; keep LAN/firewall scoped).
2. Verify license against `docs/OSS-POLICY.md`; do not add a package that is
   not allowlisted.
3. Install `rest-server` as a reviewed systemd unit; create:
   - `restic-append` user with append-only access for backups (no delete);
   - `restic-prune` credential used only by an approved prune job, stored
     root-only/offline.
4. Initialise a new restic repository or migrate via `restic copy` from the
   existing SFTP repo; preserve encryption key/password in OpenBao/Vaultwarden
   with documented recovery.
5. Update `run-backup.sh` on CT 150 to push to the rest-server URL; keep
   existing SFTP repo untouched during a 14-day overlap/rollback window.
6. Run a manual backup, `restic check`, and restore drill; verify metrics
   `lab_secondary_backup_ok`/`lab_secondary_backup_verified_ok`.
7. Update `/usr/local/sbin/restic-protection-probe` on pve3 to verify the new
   protected target (e.g. rest-server append-only config marker + repository
   path permissions) and return `tamperProtected=true` only when verified.
8. Re-run the producer `--dry-run`; post evidence; run
   `opengrc:evidence:validate`; confirm rule 45 v3 passes.

Rollback: switch CT 150 `RESTIC_REPOSITORY` back to the existing SFTP path and
remove/disable the rest-server unit; existing snapshots remain untouched.
Keep the SFTP repository read-only in the overlap window.

## Implementation steps (Option B)

1. Choose immutable target storage (separate directory on a different host or
   external/offline media) with capacity for at least one full snapshot.
2. Schedule a reviewed `restic copy --from-repo ...` job from the latest
   snapshot; before copy, ensure target has no write path from the backup
   client.
3. After copy, verify `restic check --read-data-subset=5%` (or weekly full
   check) on the copy, then apply `chattr +i` recursively (or mount read-only).
4. Add a controlled rotation procedure (root/admin unlock, retain N days,
   re-immutable) and record the newest immutable snapshot timestamp.
5. Use/install the prepared scripts on `backup-target`:
   `recovery-target-pull.sh` (pull, `restic check`, verify marker, `chattr +i`,
   retention rotation), `recovery-protection-probe.sh` (read-only forced SSH
   probe measuring the immutable verified copy) and the
   `swocts-recovery-pull.service`/`.timer` units. Return
   `tamperProtected=true` only when the verified immutable copy is present and
   recent.
6. Update docs, producer config, evidence snapshot and SI-4 validation; verify
   restore from the immutable copy in a drill.

Rollback: remove immutable flags (`chattr -i`) and disable the copy timer;
primary backup repository and schedules are unchanged.

## Verification checklist before marking SI-4 green

- [ ] Real repository protection measured by probe (no hardcoded true).
- [ ] Backup job succeeds for 3 consecutive nights, coverage 26/26, retention
      >=14 days, stale=false.
- [ ] Restore drill from protected repository/copy succeeds; checksums > 0,
      failed=0, gzip failures=0, age <=192h.
- [ ] Documented rollback tested; old repository preserved through overlap.
- [ ] Producer `--dry-run` shows `tamperProtected=true` and `restoreVerified=true`.
- [ ] Evidence recorded; SI-4 rule 45 v3 evaluates Effective with all 22
      assertions passing; docs updated.

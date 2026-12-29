# Backup retention and cleanup evidence

The backup-retention audit enforces a fixed **14-calendar-day maximum** for
automatic backup artifacts and feeds the result into OpenGRC control **CP-9
(System Backup)**.

## Scope

Covered automatic backup sets:

| Set | Location / mechanism | Cleanup |
|---|---|---|
| Proxmox `vzdump` archives, logs, notes | `Backup_Share/dump` | PVE `keep-daily=14` plus daily `prune-vzdump-age` cron on pve/pve3 |
| Internal restic snapshots | `sftp:resticbackup@172.16.16.98:/srv/lab-backups/restic-repo` | `restic forget --keep-daily 14 --prune` in `run-backup.sh` |
| Unraid `Backups` share sets | Unraid `Backup_Share` | `backup-rotation.sh` every 6h (dump, parallax dated sets, Longbox `.db`/`.db.enc`, OpenBao raft snapshots, Vaultwarden daily/pre-upgrade, flash zips, app backups) |
| App-managed Unraid backups | appdata | Kavita, PhotoPrism, Sonarr/Radarr/Prowlarr, OCR-HA (ledgers kept) |
| OpenBao raft snapshots / Vaultwarden offsite copies | `Backup_Share/openbao`, `Backup_Share/vaultwarden` | 14-day cleanup in pve3 scripts and Unraid rotation |
| Unraid host rotation script | `/boot/config/scripts/backup-rotation.sh` | booted from `/boot/config/go`, every 6 hours |

Manual/data archives on the Unraid `Backups` share (`Roms`, `Teaching`,
`UAP_UFO_Backup`, `private`) are not automatic backup artifacts and are not
deleted by the rotation.

## Request

```http
POST /api/v1/evidence
Authorization: Bearer <token>
Content-Type: application/json
Accept: application/json

{
  "id": "backup-retention-audit",
  "sha256": "<sha256 of the evidence object>",
  "evidenceType": "backup-retention",
  "capturedAt": "2026-12-29T16:30:00Z",
  "controlIdentifier": "CP-9",
  "evidence": {
    "schema": "backup-retention-audit/v1",
    "policyDays": 14,
    "verdict": "passed",
    "proxmox": {
      "staleFiles": 0,
      "oldestAgeHours": 330,
      "cleanupActive": true,
      "cleanupFresh": true,
      "retentionPolicyOk": true
    },
    "restic": {
      "staleSnapshots": 0,
      "oldestAgeHours": 50,
      "snapshotCount": 4,
      "retentionPolicyOk": true
    },
    "unraid": {
      "staleFiles": 0,
      "oldestAgeHours": 330,
      "cleanupScriptOk": true,
      "cleanupFresh": true
    },
    "hostScriptsOk": true,
    "generatedAt": "2026-12-29T16:30:00Z"
  }
}
```

`sha256` is the canonical JSON hash of `evidence`. Keep `id` stable
(`backup-retention-audit`) so each later `capturedAt` supersedes the previous
snapshot; validation evaluates the latest snapshot.

## Validation rule

An example rule for CP-9:

```json
{
  "match": { "evidence_type": "backup-retention" },
  "assert": [
    { "path": "verdict", "op": "eq", "value": "passed" },
    { "path": "policyDays", "op": "eq", "value": 14 },
    { "path": "proxmox.staleFiles", "op": "eq", "value": 0 },
    { "path": "proxmox.oldestAgeHours", "op": "lte", "value": 336 },
    { "path": "proxmox.cleanupActive", "op": "eq", "value": true },
    { "path": "proxmox.cleanupFresh", "op": "eq", "value": true },
    { "path": "proxmox.retentionPolicyOk", "op": "eq", "value": true },
    { "path": "restic.staleSnapshots", "op": "eq", "value": 0 },
    { "path": "restic.oldestAgeHours", "op": "lte", "value": 336 },
    { "path": "restic.retentionPolicyOk", "op": "eq", "value": true },
    { "path": "unraid.staleFiles", "op": "eq", "value": 0 },
    { "path": "unraid.oldestAgeHours", "op": "lte", "value": 336 },
    { "path": "unraid.cleanupScriptOk", "op": "eq", "value": true },
    { "path": "unraid.cleanupFresh", "op": "eq", "value": true },
    { "path": "hostScriptsOk", "op": "eq", "value": true },
    { "path": "evidenceAgeDays", "op": "lte", "value": 1 }
  ]
}
```

The record is stored as `unknown`; only a validation rule produces the control
status. A daily OpenGRC validation schedule (`opengrc:evidence:validate` at
:45) evaluates the snapshot after the audit timer posts it.

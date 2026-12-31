# Asset backup and rotation posture

Machine producers can push checksum-verified backup and rotation facts onto an
existing asset record. The endpoint updates metadata on `assets` only; it does
not create assets and does not decide control outcomes.

## Request

```http
POST /api/v1/assets/{asset}/posture
Authorization: Bearer <token>
Content-Type: application/json
Accept: application/json

{
  "posted_at": "2026-12-30T17:15:00Z",
  "backup": {
    "target": "Proxmox Backup_Share (vzdump)",
    "schedule": "Daily 02:00 (Proxmox cluster job)",
    "retention_days": 14,
    "last_backup_at": "2026-12-30T07:01:07Z",
    "last_restore_test_at": "2026-12-30T04:02:05Z",
    "status": "ok"
  },
  "rotation": null,
  "sha256": "<sha256 of canonical JSON of posted_at, backup and rotation>"
}
```

- `sha256` is the SHA-256 of the canonical JSON of exactly
  `{"posted_at", "backup", "rotation"}`: recursively key-sorted, compact
  separators, UTF-8, unescaped slashes. A mismatch is rejected with `422` and
  no asset fields are changed.
- `backup.target` is free text; `backup.status` is one of `ok`, `failed`,
  `unknown`, `not_configured`; `backup.retention_days` and
  `rotation.rotation_days` are 1–3650; `backup.checksum_sha256` is a lowercase
  64-character SHA-256 when supplied.
- `rotation` is either `null` (not recorded) or an object with `rotation_days`,
  `last_rotated_at` and optional `next_rotation_at`. When `next_rotation_at` is
  omitted the server computes it from `last_rotated_at + rotation_days`.
- The update also sets `last_audit_date` to the UTC date of `posted_at`. Only
  metadata is stored; never send credentials, backup contents or private keys.

The endpoint requires a Sanctum personal access token that is bound to a
non-empty `client_id` and carries the `asset.posture.write` ability. A browser
session, an unbound token or a token with only `evidence.write` receives
`403`.

## Provisioning

```bash
php artisan opengrc:token:create backup-verifier@swocts.local \
  --name=asset-posture \
  --client=backups \
  --ability=asset.posture.write
```

The token is printed once. On the lab backup host it is stored as
`OPENGRC_ASSET_POSTURE_TOKEN` in `/opt/lab-backups/opengrc-backup.env` (mode
600) alongside the existing `evidence.write` token used for backup evidence.
The token is a separate ability from `evidence.write`; create a new token and
replace the env value to rotate it.

## Lab producer

`integrations/backup-opengrc/backup_verification_audit.py` on CT 150 posts the
per-device `backup-verification` evidence snapshot and then posts one posture
update per mapped Proxmox backup target:

- per-device data comes from `lab-status` `GET /api/backup-devices`;
- `/opt/lab-backups/asset-posture-map.json` maps Proxmox VMIDs to OpenGRC asset
  IDs (`{"devices": {"100": 25, ...}}`); `null` or absent entries are reported
  as unmapped rather than guessed;
- `backup.target` is `Proxmox Backup_Share (vzdump)`, `backup.schedule` uses
  the Proxmox cluster schedule, `backup.retention_days` is the lab 14-day
  policy, `backup.status` is `ok` for a covered guest and `failed` otherwise,
  `last_backup_at` is the guest's latest successful archive timestamp and
  `last_restore_test_at` is the latest shared restic restore-drill timestamp.
- Rotation fields are left unset until an asset-level rotation producer exists;
  do not confuse them with credential rotation on `non_human_identities`.

On 30 December 2026 the first live run populated **24** matching assets (25
backup targets; CT 113 `parallax` had no asset record yet). On 31 December
2026 asset **59** (`parallax`, `10.16.60.20`, Proxmox CT 113 on pve3) was
created and mapped in `/opt/lab-backups/asset-posture-map.json`; the rerun
posted all **25** devices with zero unmapped (evidence **2575**). The nightly
Proxmox backup job succeeded on 31 December, so `backup-verification-v2`
(CP-9(1), rule 40) and CP-9(2) (rule 10) both validate **Effective**; finding
77 auto-resolved and the superseded old-rule finding 75 was resolved with a
supersession note (rule 9 is disabled).

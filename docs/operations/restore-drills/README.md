# Automated database restore drills

Reference copies of the live scheduled restore drills verified on
31 December 2026. They prove backups can be decrypted and restored into a
throwaway database without storing the backup private key on a backup host.
Details and results are in `docs/operations/database-security.md`.

| Host | Script | Schedule | Result (31 Dec 2026) |
|---|---|---|---|
| VM 1088 (OpenGRC) | `opengrc-restore-drill.sh` -> `~/opengrc-restore-drill.sh` | Sunday 04:15 UTC | 171 tables, 213 migrations, 627 `data_assets` |
| pve3 -> VM 1091 (OpenMetadata) | `pve3-openmetadata-restore-drill.sh` -> pve3 `/usr/local/sbin/openmetadata-restore-drill.sh`; `openmetadata-restore-drill-remote.sh` -> VM 1091 `/usr/local/sbin/openmetadata-restore-drill.sh` | Sunday 04:30 America/Toronto | 233 tables, 627 `table_entity` |
| OCR host (Authentik) | `authentik-db-backup.sh` -> `~/authentik/authentik-db-backup.sh`; `authentik-restore-drill.sh` -> `~/authentik/authentik-restore-drill.sh` | backup daily 02:20 UTC; drill Sunday 04:45 UTC | 230 tables, 777 migrations |

## OpenBao key access

The OpenGRC and OpenMetadata drills use the path-scoped OpenBao policy
`opengrc-backup-restore` (read on `secret/data/opengrc/backup-encryption`) and
a root-only periodic token (720 h, renewed weekly by
`/usr/local/sbin/openbao-renew-opengrc-tokens.sh` on pve3). The token is kept at:

- pve3 `/root/openbao-offline/opengrc-backup-restore-token.txt` (used by the
  pve3 OpenMetadata wrapper);
- VM 1088 `/home/rchaykoski/.config/opengrc/backup-restore-token` (mode 600,
  used by the OpenGRC drill).

The private key is fetched into a temporary GNUPGHOME at run time and removed
by the script trap. The OpenMetadata remote script receives the key only over
SSH stdin; no key file or token is stored on VM 1091.

## Vaultwarden backup reference

The work and personal vault backup change lives in
`/usr/local/sbin/vaultwarden-backup.sh` on CT 101 (backup
`vaultwarden-backup.sh.bak-before-personal-20261231`). It snapshots and
integrity-checks both `/vw-data` and `/vw-data-personal`, encrypts one daily
archive, verifies decrypt/extract, and keeps 14 days; the offsite copy is
handled by `/usr/local/sbin/vaultwarden-offsite-backup.sh` on pve3.

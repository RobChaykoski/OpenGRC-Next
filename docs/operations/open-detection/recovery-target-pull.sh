#!/usr/bin/env bash
# Pull the primary restic repository from pve3 to the isolated recovery target,
# verify a complete copy and freeze it read-only/immutable.
#
# Runs as root on the recovery-target VM only. The recovery target initiates
# the connection; production hosts never get a write path into this copy.
# Configure in /etc/swocts/recovery-target.env (root mode 600):
#   PRIMARY_RSYNC_SOURCE  e.g. resticpull@172.16.16.98:/srv/lab-backups/restic-repo/
#   PRIMARY_SSH_KEY       root-only private key for the restricted read-only pull
#   PRIMARY_SSH_KNOWN_HOSTS
#   RESTIC_PASSWORD_FILE  root-only restic repository password file
# Optional: PROTECTED_DIR, STAGING_PARENT, RETENTION_COPIES,
#           VERIFY_READ_DATA_SUBSET, MIN_FREE_GB, STATUS_FILE.
set -euo pipefail
umask 077

CONFIG_FILE="${RECOVERY_TARGET_CONFIG:-/etc/swocts/recovery-target.env}"
if [ -r "$CONFIG_FILE" ]; then
  # shellcheck disable=SC1090
  . "$CONFIG_FILE"
fi

PRIMARY_RSYNC_SOURCE="${PRIMARY_RSYNC_SOURCE:?PRIMARY_RSYNC_SOURCE is required}"
PRIMARY_SSH_KEY="${PRIMARY_SSH_KEY:?PRIMARY_SSH_KEY is required}"
PRIMARY_SSH_KNOWN_HOSTS="${PRIMARY_SSH_KNOWN_HOSTS:-/etc/swocts/recovery-primary-known_hosts}"
RESTIC_PASSWORD_FILE="${RESTIC_PASSWORD_FILE:?RESTIC_PASSWORD_FILE is required}"
PROTECTED_DIR="${PROTECTED_DIR:-/srv/recovery-backups/protected}"
STAGING_PARENT="${STAGING_PARENT:-/srv/recovery-backups/staging}"
RETENTION_COPIES="${RETENTION_COPIES:-2}"
VERIFY_READ_DATA_SUBSET="${VERIFY_READ_DATA_SUBSET:-5%}"
MIN_FREE_GB="${MIN_FREE_GB:-20}"
STATUS_FILE="${STATUS_FILE:-/var/lib/swocts-recovery/last-run.json}"
RESTIC_BIN="${RESTIC_BIN:-restic}"
RSYNC_BIN="${RSYNC_BIN:-rsync}"
LOCK_FILE="${LOCK_FILE:-/run/lock/swocts-recovery-pull.lock}"

log() {
  printf '%s swocts-recovery-pull: %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$*" >&2
}

die() {
  log "ERROR: $*"
  exit 1
}

[ "$(id -u)" -eq 0 ] || die "must run as root"
[ -n "$PRIMARY_RSYNC_SOURCE" ] || die "PRIMARY_RSYNC_SOURCE is empty"
[ -r "$PRIMARY_SSH_KEY" ] || die "PRIMARY_SSH_KEY is not readable: $PRIMARY_SSH_KEY"
[ -r "$RESTIC_PASSWORD_FILE" ] || die "RESTIC_PASSWORD_FILE is not readable: $RESTIC_PASSWORD_FILE"
command -v "$RESTIC_BIN" >/dev/null 2>&1 || die "restic not found"
command -v "$RSYNC_BIN" >/dev/null 2>&1 || die "rsync not found"
command -v chattr >/dev/null 2>&1 || die "chattr not found"
command -v flock >/dev/null 2>&1 || die "flock not found"
case "$RETENTION_COPIES" in ''|*[!0-9]*) die "RETENTION_COPIES must be a positive integer" ;; esac
[ "$RETENTION_COPIES" -ge 1 ] || die "RETENTION_COPIES must be at least 1"

mkdir -p "$PROTECTED_DIR" "$STAGING_PARENT" "$(dirname "$STATUS_FILE")" "$(dirname "$LOCK_FILE")"
exec 9>"$LOCK_FILE"
flock -n 9 || { log "another pull is already running"; exit 0; }

AVAIL_KB="$(df -Pk "$PROTECTED_DIR" | awk 'NR==2 {print $4}')"
MIN_KB=$((MIN_FREE_GB * 1024 * 1024))
[ "$AVAIL_KB" -ge "$MIN_KB" ] || die "less than ${MIN_FREE_GB} GB free in $PROTECTED_DIR"

STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
STAGE_DIR="$STAGING_PARENT/staging-$STAMP-$$"
FINAL_DIR="$PROTECTED_DIR/restic-$STAMP"

cleanup() {
  if [ -n "${STAGE_DIR:-}" ] && [ -d "$STAGE_DIR" ]; then
    chattr -R -i "$STAGE_DIR" 2>/dev/null || true
    rm -rf "$STAGE_DIR"
  fi
}
trap cleanup EXIT

chmod 700 "$PROTECTED_DIR" "$STAGING_PARENT"
mkdir -p "$STAGE_DIR"
chmod 700 "$STAGE_DIR"

log "pulling primary repository into staging"
SSH_CMD="ssh -i $PRIMARY_SSH_KEY -o BatchMode=yes -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=$PRIMARY_SSH_KNOWN_HOSTS"
"$RSYNC_BIN" -a --delete --numeric-ids --no-owner --no-group -e "$SSH_CMD" "$PRIMARY_RSYNC_SOURCE" "$STAGE_DIR/"

# Locks are transient and must not be frozen into a recovery copy.
if [ -d "$STAGE_DIR/locks" ]; then
  find "$STAGE_DIR/locks" -mindepth 1 -maxdepth 1 -type f -delete
fi

log "verifying copied repository"
SNAPSHOT_COUNT="$("$RESTIC_BIN" -r "$STAGE_DIR" --password-file "$RESTIC_PASSWORD_FILE" snapshots --json | grep -o '"short_id"' | wc -l | tr -d ' ')"
[ "$SNAPSHOT_COUNT" -gt 0 ] || die "copied repository has no snapshots"
"$RESTIC_BIN" -r "$STAGE_DIR" --password-file "$RESTIC_PASSWORD_FILE" check --read-data-subset="$VERIFY_READ_DATA_SUBSET"

cat > "$STAGE_DIR/.recovery-verified" <<EOF
verified=true
verifiedEpoch=$(date -u +%s)
verifiedAt=$(date -u +%Y-%m-%dT%H:%M:%SZ)
snapshotCount=$SNAPSHOT_COUNT
resticCheck=ok
dataSubset=$VERIFY_READ_DATA_SUBSET
EOF
chmod 600 "$STAGE_DIR/.recovery-verified"

log "freezing immutable copy"
# Order: immutable files/subdirs first, rename top dir while still mutable,
# then mark the top directory immutable.
find "$STAGE_DIR" -mindepth 1 -depth -exec chattr +i {} +
mv "$STAGE_DIR" "$FINAL_DIR"
chattr +i "$FINAL_DIR"
STAGE_DIR=""

case "$(lsattr -d "$FINAL_DIR" 2>/dev/null | awk '{print $1}')" in
  *i*) ;;
  *) die "immutable flag was not applied to $FINAL_DIR" ;;
esac

# Rotate old protected copies only after the new copy is verified and frozen.
mapfile -t COPIES < <(find "$PROTECTED_DIR" -mindepth 1 -maxdepth 1 -type d -name 'restic-*' | sort)
if [ "${#COPIES[@]}" -gt "$RETENTION_COPIES" ]; then
  DELETE_COUNT=$(( ${#COPIES[@]} - RETENTION_COPIES ))
  for ((i = 0; i < DELETE_COUNT; i++)); do
    OLD_DIR="${COPIES[$i]}"
    log "removing old protected copy $(basename "$OLD_DIR")"
    chattr -R -i "$OLD_DIR" 2>/dev/null || true
    rm -rf "$OLD_DIR"
  done
fi

PROTECTED_COUNT="$(find "$PROTECTED_DIR" -mindepth 1 -maxdepth 1 -type d -name 'restic-*' | wc -l | tr -d ' ')"
TMP_STATUS="$STATUS_FILE.tmp"
printf '{"ok":true,"verifiedAt":"%s","protectedCopy":"%s","snapshotCount":%s,"protectedCopies":%s,"dataSubset":"%s"}\n' \
  "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$FINAL_DIR" "$SNAPSHOT_COUNT" "$PROTECTED_COUNT" "$VERIFY_READ_DATA_SUBSET" > "$TMP_STATUS"
mv -f "$TMP_STATUS" "$STATUS_FILE"
chmod 600 "$STATUS_FILE"

log "completed protected copy $FINAL_DIR ($SNAPSHOT_COUNT snapshots, $PROTECTED_COUNT protected copies retained)"

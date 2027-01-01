#!/bin/sh
# Read-only recovery-copy protection probe for the ransomware posture producer.
# Installed as a forced SSH command on the recovery target. Prints booleans and
# a timestamp only; never returns repository contents or credentials.
set -eu
PROTECTED_DIR="${RECOVERY_PROTECTED_DIR:-/srv/recovery-backups/protected}"
MAX_AGE_HOURS="${RECOVERY_MAX_AGE_HOURS:-48}"
MIN_COPIES="${RECOVERY_MIN_COPIES:-1}"
NOW_EPOCH="$(date -u +%s)"
NOW="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
READ_ONLY=false
IMMUTABLE=false
APPEND_ONLY=false
VERIFIED=false
TAMPER=false
PROTECTED_COUNT=0
NEWEST_AGE_HOURS=0
AVAILABLE=false

count_protected() {
  n=0
  for d in "$PROTECTED_DIR"/restic-*; do
    [ -d "$d" ] || continue
    [ -f "$d/.recovery-verified" ] || continue
    case "$(lsattr -d "$d" 2>/dev/null | awk '{print $1}')" in *i*) ;; *) continue ;; esac
    grep -q '^verified=true$' "$d/.recovery-verified" 2>/dev/null || continue
    n=$((n + 1))
  done
  printf '%s' "$n"
}

if [ -d "$PROTECTED_DIR" ]; then
  AVAILABLE=true
  LATEST="$(find "$PROTECTED_DIR" -mindepth 1 -maxdepth 1 -type d -name 'restic-*' 2>/dev/null | sort | tail -1)"
  if [ -n "${LATEST:-}" ]; then
    MOUNT_OPTS="$(findmnt -T "$LATEST" -no OPTIONS 2>/dev/null || true)"
    case ",$MOUNT_OPTS," in *,ro,*) READ_ONLY=true ;; esac
    case "$(lsattr -d "$LATEST" 2>/dev/null | awk '{print $1}')" in
      *i*) IMMUTABLE=true ;;
    esac
    case "$(lsattr -d "$LATEST" 2>/dev/null | awk '{print $1}')" in
      *a*) APPEND_ONLY=true ;;
    esac
    VERIFIED_COUNT="$(count_protected)"
    PROTECTED_COUNT="$VERIFIED_COUNT"
    if [ -f "$LATEST/.recovery-verified" ]; then
      MARKER="$LATEST/.recovery-verified"
      VERIFIED_EPOCH="$(sed -n 's/^verifiedEpoch=//p' "$MARKER" | head -1)"
      VERIFIED_VALUE="$(sed -n 's/^verified=//p' "$MARKER" | head -1)"
      CHECK_VALUE="$(sed -n 's/^resticCheck=//p' "$MARKER" | head -1)"
      SNAPSHOT_COUNT="$(sed -n 's/^snapshotCount=//p' "$MARKER" | head -1)"
      case "$(lsattr "$MARKER" 2>/dev/null | awk '{print $1}')" in
        *i*) MARKER_IMMUTABLE=true ;;
        *) MARKER_IMMUTABLE=false ;;
      esac
      case "$VERIFIED_EPOCH" in ''|*[!0-9]*) VERIFIED_EPOCH=0 ;; esac
      case "$SNAPSHOT_COUNT" in ''|*[!0-9]*) SNAPSHOT_COUNT=0 ;; esac
      if [ "$VERIFIED_VALUE" = "true" ] && [ "$CHECK_VALUE" = "ok" ] \
         && [ "$SNAPSHOT_COUNT" -gt 0 ] && [ "$VERIFIED_EPOCH" -gt 0 ] \
         && [ "$MARKER_IMMUTABLE" = "true" ]; then
        VERIFIED=true
        AGE_SECONDS=$((NOW_EPOCH - VERIFIED_EPOCH))
        if [ "$AGE_SECONDS" -lt 0 ]; then AGE_SECONDS=0; fi
        NEWEST_AGE_HOURS=$((AGE_SECONDS / 3600))
      fi
    fi
    if [ "$VERIFIED" = "true" ] && [ "$PROTECTED_COUNT" -ge "$MIN_COPIES" ] \
       && [ "$NEWEST_AGE_HOURS" -le "$MAX_AGE_HOURS" ] \
       && { [ "$READ_ONLY" = "true" ] || [ "$IMMUTABLE" = "true" ] || [ "$APPEND_ONLY" = "true" ]; }; then
      TAMPER=true
    fi
  fi
fi

printf '{"probe":"restic-recovery-copy-protection","available":%s,"readOnly":%s,"immutable":%s,"appendOnly":%s,"tamperProtected":%s,"probedAt":"%s","protectedCopies":%s,"newestProtectedAgeHours":%s,"verified":%s}\n' \
  "$AVAILABLE" "$READ_ONLY" "$IMMUTABLE" "$APPEND_ONLY" "$TAMPER" "$NOW" "$PROTECTED_COUNT" "$NEWEST_AGE_HOURS" "$VERIFIED"

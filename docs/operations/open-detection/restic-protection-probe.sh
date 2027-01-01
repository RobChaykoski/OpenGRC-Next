#!/bin/sh
# Read-only restic repository protection probe for the ransomware posture producer.
# Installed as a forced SSH command on pve3; prints booleans and a timestamp only.
set -eu
REPO="${RESTIC_REPO_PATH:-/srv/lab-backups/restic-repo}"
NOW="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
if [ ! -d "$REPO" ]; then
  printf '{"probe":"restic-repo-protection","available":false,"readOnly":false,"immutable":false,"appendOnly":false,"tamperProtected":false,"probedAt":"%s"}\n' "$NOW"
  exit 0
fi
ATTRS="$(lsattr -d "$REPO" 2>/dev/null | awk '{print $1}' || true)"
IMMUTABLE=false
APPEND_ONLY=false
case "$ATTRS" in *i*) IMMUTABLE=true ;; esac
case "$ATTRS" in *a*) APPEND_ONLY=true ;; esac
MOUNT_OPTS="$(findmnt -T "$REPO" -no OPTIONS 2>/dev/null || true)"
READ_ONLY=false
case ",$MOUNT_OPTS," in *,ro,*) READ_ONLY=true ;; esac
TAMPER=false
if [ "$READ_ONLY" = true ] || [ "$IMMUTABLE" = true ] || [ "$APPEND_ONLY" = true ]; then
  TAMPER=true
fi
printf '{"probe":"restic-repo-protection","available":true,"readOnly":%s,"immutable":%s,"appendOnly":%s,"tamperProtected":%s,"probedAt":"%s"}\n' \
  "$READ_ONLY" "$IMMUTABLE" "$APPEND_ONLY" "$TAMPER" "$NOW"

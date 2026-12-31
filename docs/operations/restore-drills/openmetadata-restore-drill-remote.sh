#!/usr/bin/env bash
set -euo pipefail
umask 077

BACKUP_DIR=/opt/openmetadata/backups
STACK=/opt/openmetadata
SCRATCH_DB="openmetadata_restore_test_$(date -u +%s)"
TS=$(date -u +%Y-%m-%dT%H:%M:%SZ)

TMPDIR=$(mktemp -d)
CLEANUP_DB=0
cleanup() {
  if [ "$CLEANUP_DB" = "1" ]; then
    (cd "$STACK" && docker compose exec -T postgresql psql -q -U postgres -d postgres -c "DROP DATABASE IF EXISTS \"$SCRATCH_DB\";" >/dev/null 2>&1) || true
  fi
  rm -rf "$TMPDIR"
}
trap cleanup EXIT

DUMP=$(ls -1t "$BACKUP_DIR"/openmetadata-db-[0-9]*.sql.gz.gpg 2>/dev/null | head -1 || true)
if [ -z "$DUMP" ] || [ ! -s "$DUMP" ]; then
  echo "$TS openmetadata restore drill FAILED: no backup archive in $BACKUP_DIR" >&2
  exit 1
fi

cat > "$TMPDIR/private.key"
if [ ! -s "$TMPDIR/private.key" ]; then
  echo "$TS openmetadata restore drill FAILED: no backup private key supplied on stdin" >&2
  exit 1
fi
chmod 600 "$TMPDIR/private.key"

export GNUPGHOME="$TMPDIR/gnupg"
mkdir -m 700 "$GNUPGHOME"
gpg --batch --quiet --import "$TMPDIR/private.key" 2>/dev/null
rm -f "$TMPDIR/private.key"

gpg --batch --quiet --decrypt "$DUMP" 2>/dev/null | gzip -t

(cd "$STACK" && docker compose exec -T postgresql psql -q -v ON_ERROR_STOP=1 -U postgres -d postgres -c "CREATE DATABASE \"$SCRATCH_DB\";" >/dev/null)
CLEANUP_DB=1

if ! gpg --batch --quiet --decrypt "$DUMP" 2>/dev/null | gzip -dc | \
  (cd "$STACK" && docker compose exec -T postgresql psql -q -v ON_ERROR_STOP=1 -U postgres -d "$SCRATCH_DB" >/dev/null 2>"$TMPDIR/restore.err"); then
  echo "$TS openmetadata restore drill FAILED: psql restore failed dump=$DUMP" >&2
  tail -5 "$TMPDIR/restore.err" >&2 || true
  exit 1
fi

LIVE_TABLES=$(cd "$STACK" && docker compose exec -T postgresql psql -q -t -A -U postgres -d openmetadata_db -c "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'public';" | tr -d '[:space:]')
RESTORED_COUNTS=$(cd "$STACK" && docker compose exec -T postgresql psql -q -t -A -U postgres -d "$SCRATCH_DB" -c "SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'public') || '|' || (SELECT COUNT(*) FROM table_entity);")
RESTORED_TABLES=$(printf '%s' "$RESTORED_COUNTS" | awk -F'|' '{print $1}')
RESTORED_ENTITIES=$(printf '%s' "$RESTORED_COUNTS" | awk -F'|' '{print $2}')

if [ -z "$RESTORED_TABLES" ] || [ "$RESTORED_TABLES" -ne "$LIVE_TABLES" ]; then
  echo "$TS openmetadata restore drill FAILED: table count mismatch restored=$RESTORED_TABLES live=$LIVE_TABLES dump=$DUMP" >&2
  exit 1
fi
if [ -z "$RESTORED_ENTITIES" ] || [ "$RESTORED_ENTITIES" -lt 1 ]; then
  echo "$TS openmetadata restore drill FAILED: restored table_entity count is '$RESTORED_ENTITIES' dump=$DUMP" >&2
  exit 1
fi

echo "$TS openmetadata restore drill ok: $DUMP tables=$RESTORED_TABLES table_entities=$RESTORED_ENTITIES"

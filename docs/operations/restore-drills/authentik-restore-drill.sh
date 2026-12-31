#!/usr/bin/env bash
set -euo pipefail
umask 077

BASE=/home/rchaykoski/authentik
DIR="$BASE/scheduled"
CONTAINER=authentik-postgresql-1

DUMP="${1:-}"
if [ -z "$DUMP" ]; then
  DUMP=$(ls -1t "$DIR"/authentik-db-*.sql.gz 2>/dev/null | head -1 || true)
fi
if [ -z "$DUMP" ] || [ ! -s "$DUMP" ]; then
  echo "$(date -u +%Y-%m-%dT%H:%M:%SZ) authentik restore drill: no backup found in $DIR" >&2
  exit 1
fi

SCRATCH="authentik_restore_test_$(date -u +%s)"
CLEANUP_NEEDED=0

cleanup() {
  if [ "$CLEANUP_NEEDED" = "1" ]; then
    docker exec "$CONTAINER" sh -c 'dropdb -U "$POSTGRES_USER" --if-exists "$1"' sh "$SCRATCH" >/dev/null 2>&1 || true
  fi
}
trap cleanup EXIT

gzip -t "$DUMP"
docker exec "$CONTAINER" sh -c 'createdb -U "$POSTGRES_USER" "$1"' sh "$SCRATCH"
CLEANUP_NEEDED=1

gzip -dc "$DUMP" | docker exec -i "$CONTAINER" sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$1" >/dev/null' sh "$SCRATCH"

COUNTS=$(docker exec "$CONTAINER" sh -c 'psql -v ON_ERROR_STOP=1 -tAc "select count(*) from information_schema.tables where table_schema = '\''public'\''; select count(*) from django_migrations;" -U "$POSTGRES_USER" -d "$1"' sh "$SCRATCH")
TABLES=$(printf '%s\n' "$COUNTS" | sed -n '1p' | tr -d ' ')
MIGRATIONS=$(printf '%s\n' "$COUNTS" | sed -n '2p' | tr -d ' ')

if [ -z "$TABLES" ] || [ "$TABLES" -lt 100 ]; then
  echo "$(date -u +%Y-%m-%dT%H:%M:%SZ) authentik restore drill FAILED: unexpected table count '$TABLES'" >&2
  exit 1
fi
if [ -z "$MIGRATIONS" ] || [ "$MIGRATIONS" -lt 1 ]; then
  echo "$(date -u +%Y-%m-%dT%H:%M:%SZ) authentik restore drill FAILED: unexpected migration count '$MIGRATIONS'" >&2
  exit 1
fi

echo "$(date -u +%Y-%m-%dT%H:%M:%SZ) authentik restore drill ok: $DUMP -> $SCRATCH tables=$TABLES migrations=$MIGRATIONS"

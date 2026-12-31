#!/usr/bin/env bash
set -euo pipefail
umask 077

BASE=/home/rchaykoski/authentik
DIR="$BASE/scheduled"
CONTAINER=authentik-postgresql-1
RETENTION_DAYS=14
STAMP=$(date -u +%Y%m%d-%H%M%S)

mkdir -p "$DIR"
chmod 700 "$DIR"

TMP="$DIR/.authentik-db-$STAMP.sql.gz.tmp"
OUT="$DIR/authentik-db-$STAMP.sql.gz"

if docker exec "$CONTAINER" sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB"' | gzip -c > "$TMP"; then
  gzip -t "$TMP"
  mv "$TMP" "$OUT"
  chmod 600 "$OUT"
else
  rm -f "$TMP"
  echo "$(date -u +%Y-%m-%dT%H:%M:%SZ) authentik backup failed" >&2
  exit 1
fi

find "$DIR" -maxdepth 1 -type f -name 'authentik-db-*.sql.gz' -mtime +"$RETENTION_DAYS" -delete
echo "$(date -u +%Y-%m-%dT%H:%M:%SZ) authentik backup ok: $OUT $(stat -c%s "$OUT") bytes"

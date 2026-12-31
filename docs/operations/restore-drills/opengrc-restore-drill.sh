#!/usr/bin/env bash
set -euo pipefail
umask 077

DEST="$HOME/db-backups"
TOKEN_FILE="$HOME/.config/opengrc/backup-restore-token"
OPENBAO_URL="${OPENBAO_URL:-https://openbao.swocts.com:8200}"
LIVE_DB_CONTAINER=opengrc-db-1
SCRATCH_NAME="opengrc-restore-drill-$$"
SCRATCH_DB=opengrc_restore_test
TS=$(date -u +%Y-%m-%dT%H:%M:%SZ)

TMPDIR=$(mktemp -d)
cleanup() {
  docker rm -f "$SCRATCH_NAME" >/dev/null 2>&1 || true
  rm -rf "$TMPDIR"
}
trap cleanup EXIT

DUMP=$(ls -1t "$DEST"/opengrc-[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9].sql.gz.gpg 2>/dev/null | head -1 || true)
if [ -z "$DUMP" ] || [ ! -s "$DUMP" ]; then
  echo "$TS opengrc restore drill FAILED: no backup archive in $DEST" >&2
  exit 1
fi

if [ ! -r "$TOKEN_FILE" ]; then
  echo "$TS opengrc restore drill FAILED: missing OpenBao token file $TOKEN_FILE" >&2
  exit 1
fi
TOKEN=$(tr -d '\r\n' < "$TOKEN_FILE")

python3 - "$OPENBAO_URL" "$TOKEN" "$TMPDIR/private.key" <<'PY'
import json, sys, urllib.request
url, token, out = sys.argv[1], sys.argv[2], sys.argv[3]
req = urllib.request.Request(url.rstrip('/') + '/v1/secret/data/opengrc/backup-encryption')
req.add_header('X-Vault-Token', token)
with urllib.request.urlopen(req, timeout=20) as resp:
    payload = json.loads(resp.read().decode())
key = payload.get('data', {}).get('data', {}).get('private_key')
if not isinstance(key, str) or not key.strip():
    raise SystemExit('OpenBao response did not contain the backup private key')
with open(out, 'w', encoding='utf-8') as handle:
    handle.write(key if key.endswith('\n') else key + '\n')
PY
chmod 600 "$TMPDIR/private.key"

export GNUPGHOME="$TMPDIR/gnupg"
mkdir -m 700 "$GNUPGHOME"
gpg --batch --quiet --import "$TMPDIR/private.key" 2>/dev/null
rm -f "$TMPDIR/private.key"

gpg --batch --quiet --decrypt "$DUMP" 2>/dev/null | gzip -t

PASSWORD=$(python3 -c 'import secrets; print(secrets.token_hex(24))')
docker run -d --name "$SCRATCH_NAME" \
  -e MYSQL_ROOT_PASSWORD="$PASSWORD" \
  -e MYSQL_DATABASE="$SCRATCH_DB" \
  mysql:8.4 --skip-log-bin >/dev/null

READY=0
for _ in $(seq 1 60); do
  if docker exec "$SCRATCH_NAME" sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysqladmin ping -h 127.0.0.1 -uroot --silent' >/dev/null 2>&1; then
    READY=1
    break
  fi
  sleep 2
done
if [ "$READY" != "1" ]; then
  echo "$TS opengrc restore drill FAILED: scratch MySQL did not become ready" >&2
  exit 1
fi

gpg --batch --quiet --decrypt "$DUMP" 2>/dev/null | gzip -dc | \
  docker exec -i "$SCRATCH_NAME" sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot "$1"' sh "$SCRATCH_DB"

LIVE_COUNTS=$(docker exec "$LIVE_DB_CONTAINER" sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot -N -B "$MYSQL_DATABASE" -e "SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()), (SELECT COUNT(*) FROM migrations), (SELECT COUNT(*) FROM data_assets);"')
RESTORED_COUNTS=$(docker exec "$SCRATCH_NAME" sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot -N -B "$1" -e "SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()), (SELECT COUNT(*) FROM migrations), (SELECT COUNT(*) FROM data_assets);"' sh "$SCRATCH_DB")
LIVE_TABLES=$(printf '%s' "$LIVE_COUNTS" | awk '{print $1}')
LIVE_MIGRATIONS=$(printf '%s' "$LIVE_COUNTS" | awk '{print $2}')
RESTORED_TABLES=$(printf '%s' "$RESTORED_COUNTS" | awk '{print $1}')
RESTORED_MIGRATIONS=$(printf '%s' "$RESTORED_COUNTS" | awk '{print $2}')
RESTORED_ASSETS=$(printf '%s' "$RESTORED_COUNTS" | awk '{print $3}')

if [ -z "$RESTORED_TABLES" ] || [ "$RESTORED_TABLES" -ne "$LIVE_TABLES" ]; then
  echo "$TS opengrc restore drill FAILED: table count mismatch restored=$RESTORED_TABLES live=$LIVE_TABLES dump=$DUMP" >&2
  exit 1
fi
if [ -z "$RESTORED_MIGRATIONS" ] || [ "$RESTORED_MIGRATIONS" -lt 1 ] || [ "$RESTORED_MIGRATIONS" -gt "$LIVE_MIGRATIONS" ]; then
  echo "$TS opengrc restore drill FAILED: migration count restored=$RESTORED_MIGRATIONS live=$LIVE_MIGRATIONS dump=$DUMP" >&2
  exit 1
fi
if [ -z "$RESTORED_ASSETS" ] || [ "$RESTORED_ASSETS" -lt 1 ]; then
  echo "$TS opengrc restore drill FAILED: restored data_assets count is '$RESTORED_ASSETS' dump=$DUMP" >&2
  exit 1
fi

MIGRATIONS_BEHIND=$((LIVE_MIGRATIONS - RESTORED_MIGRATIONS))
echo "$TS opengrc restore drill ok: $DUMP tables=$RESTORED_TABLES migrations=$RESTORED_MIGRATIONS behind_live=$MIGRATIONS_BEHIND data_assets=$RESTORED_ASSETS"

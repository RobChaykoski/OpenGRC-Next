#!/usr/bin/env bash
set -euo pipefail
umask 077

TOKEN_FILE=/root/openbao-offline/opengrc-backup-restore-token.txt
OPENBAO_URL="${OPENBAO_URL:-https://openbao.swocts.com:8200}"
REMOTE=ubuntu@172.16.16.89

TMPDIR=$(mktemp -d)
trap 'rm -rf "$TMPDIR"' EXIT

if [ ! -r "$TOKEN_FILE" ]; then
  echo "$(date -u +%Y-%m-%dT%H:%M:%SZ) openmetadata restore drill FAILED: missing token file $TOKEN_FILE" >&2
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

ssh -o BatchMode=yes -o ConnectTimeout=10 "$REMOTE" 'sudo -n /usr/local/sbin/openmetadata-restore-drill.sh' < "$TMPDIR/private.key"

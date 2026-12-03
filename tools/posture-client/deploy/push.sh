#!/usr/bin/env bash
# Push the posture client and its units to the hosts that run it.
#
# Usage: deploy/push.sh [host ...]
# Default hosts: openwebui ollamapt2 (from ~/.ssh/config).

set -euo pipefail

cd "$(dirname "$0")/.."

hosts=("$@")

if [ ${#hosts[@]} -eq 0 ]; then
  hosts=(openwebui ollamapt2)
fi

for host in "${hosts[@]}"; do
  echo "== ${host}"
  scp -q posture_client.py "${host}:/usr/local/bin/opengrc-posture"
  scp -q deploy/opengrc-posture.service deploy/opengrc-posture.timer "${host}:/etc/systemd/system/"
  ssh "${host}" '
    set -e
    chmod 755 /usr/local/bin/opengrc-posture
    mkdir -p /var/lib/opengrc-posture
    chmod 750 /var/lib/opengrc-posture
    systemctl daemon-reload
    systemctl enable --now opengrc-posture.timer >/dev/null 2>&1 || true
    systemctl start opengrc-posture.service
    systemctl show -p Result --value opengrc-posture.service
    stat -c "%a %s %n" /var/lib/opengrc-posture/inventory.json
  '
done

# Open detection / ransomware posture pilot runbook

Reference for ADR 0080. The full contract is in
[../../integrations/ransomware-posture.md](../../integrations/ransomware-posture.md).

## Installed locations

| Item | Location |
|---|---|
| Producer script | `docs/operations/open-detection/collect_wazuh_ransomware_posture.py`; on Wazuh manager `/opt/opengrc-open-detection/collect_wazuh_ransomware_posture.py` (root, mode 700) |
| Producer config | `/etc/swocts/ransomware-posture.json` on Wazuh manager (root, mode 600; contains Wazuh API and OpenGRC API credentials) |
| Canary files + manifest | `/etc/swocts-canary/` (mode 700) and `/etc/swocts-canary-manifest.json` (mode 600) |
| Manager config backup | `/var/ossec/etc/ossec.conf.bak-before-canary-20261231` |
| Cron | `/etc/cron.d/swocts-ransomware-posture` on Wazuh manager (hourly at :25 UTC) |
| Log | `/var/log/swocts-ransomware-posture.log` (mode 600, root only) |

## Install / test from opengrc-prod

1. Create a client-bound token for the producer (never commit or print it):

   ```bash
   docker compose exec -T -e HOME=/tmp app php artisan opengrc:token:create \
     admin@swocts.com --name=wazuh-ransomware-posture --client=wazuh \
     --ability=evidence.write
   ```

   Write it directly into the root-only producer config on the Wazuh manager;
   rotate the token in both places together.

2. The producer config keys are:

   ```json
   {
     "wazuh_api": "https://wazuh-api.swocts.com",
     "wazuh_username": "opengrc",
     "wazuh_password": "<read-only Wazuh API password>",
     "opengrc_url": "https://opengrc.swocts.com",
     "opengrc_token": "<client-bound evidence.write token>",
     "canary_dir": "/etc/swocts-canary",
     "canary_manifest": "/etc/swocts-canary-manifest.json",
     "manager_ossec_conf": "/var/ossec/etc/ossec.conf",
     "alerts_file": "/var/ossec/logs/alerts/alerts.json",
     "opnsense_agent_name": "Home-OPNFW.swocts.com"
   }
   ```

   Keep it root-owned mode 600. The producer only sends counts, booleans and
   timestamps; it logs only the summary, never credentials.

3. Verify and run:

   ```bash
   sudo /usr/bin/python3 /opt/opengrc-open-detection/collect_wazuh_ransomware_posture.py --dry-run
   sudo /usr/bin/python3 /opt/opengrc-open-detection/collect_wazuh_ransomware_posture.py
   sudo tail -40 /var/log/swocts-ransomware-posture.log
   ```

4. Run validation on OpenGRC:

   ```bash
   cd ~/opengrc
   docker compose exec -T -e HOME=/tmp app php artisan opengrc:evidence:validate
   ```

## What was verified on 31 December 2026

- Wazuh manager manager-host canary FIM realtime test triggered rule 550
  (`File modified`, level 7) at `2026-12-31T20:17:20.474+0000`; canary source
  file restored and hash checked intact.
- Wazuh API: 12 managed endpoint agents, 11 active (91.7%); `Home-OPNFW.swocts.com`
  (OPNsense agent 006) active.
- OPNsense Wazuh agent is active; OPNsense firewall/syslog telemetry forwarding
  is not yet tuned/validated and remains a next slice. No automatic containment
  or active response is enabled.
- First ransomware-posture evidence snapshot linked to control `SI-4` and
  evaluated by the deterministic rule; raw alerts and paths stay in Wazuh.

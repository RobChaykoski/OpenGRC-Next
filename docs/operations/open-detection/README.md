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
     "wazuh_api": "https://172.16.16.5:55000",
     "wazuh_username": "opengrc",
     "wazuh_password": "<read-only Wazuh API password>",
     "wazuh_ca_file": "/etc/swocts/wazuh-api-ca.pem",
     "opengrc_url": "https://opengrc.swocts.com",
     "opengrc_token": "<client-bound evidence.write token>",
     "canary_dir": "/etc/swocts-canary",
     "canary_manifest": "/etc/swocts-canary-manifest.json",
     "manager_ossec_conf": "/var/ossec/etc/ossec.conf",
     "alerts_file": "/var/ossec/logs/alerts/alerts.json",
     "opnsense_agent_name": "Home-OPNFW.swocts.com"
   }
   ```

   Keep it root-owned mode 600. The Wazuh manager's internal DNS stub resolver
   does not resolve `opengrc.swocts.com` reliably, so the host also has
   `/etc/hosts` entry `172.16.16.11 opengrc.swocts.com` (NPM TLS front) and the
   Wazuh API is addressed by IP with `/var/ossec/api/configuration/ssl/server.crt`
   copied to `/etc/swocts/wazuh-api-ca.pem` (mode 600). The producer only sends
   counts, booleans and timestamps; it logs only the summary, never credentials.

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
- First live ransomware-posture snapshot posted at `2026-12-31T20:23:24Z`:
  evidence record **2735**, linked to control `SI-4`, validation rule **45**
  (`ransomware-posture`) evaluated **Effective** on validation **9378** with
  all seven assertions passing (3/3 canary intact, FIM realtime, 91.7% active
  coverage, OPNsense agent active, fresh evidence). Raw alerts and paths stay
  in Wazuh; OpenGRC stores only counts, booleans and timestamps.
- Cron installed hourly at :25 UTC; log file `/var/log/swocts-ransomware-posture.log`
  is root-only mode 600.

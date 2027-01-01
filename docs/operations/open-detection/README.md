# Open detection / ransomware posture pilot runbook

Reference for ADR 0080. The full contract is in
[../../integrations/ransomware-posture.md](../../integrations/ransomware-posture.md).

The measurement programme for detection, investigation and response efficacy is
in [behavioural-detection-metrics.md](behavioural-detection-metrics.md)
(ADR 0081, evidence contract
[../../integrations/behaviour-detection-validation.md](../../integrations/behaviour-detection-validation.md)).
It is deliberately separate from tool activity counts; compute it with
`php artisan opengrc:detection:metrics [--json]` or open **Detection efficacy**
in the OpenGRC UI (`/app/detection-efficacy`, Assurance navigation). The UI
page computes live from the evidence ledger and also shows the latest
ransomware posture snapshot with its SI-4 validation result.

## Installed locations

| Item | Location |
|---|---|
| Producer script | `docs/operations/open-detection/collect_wazuh_ransomware_posture.py`; on Wazuh manager `/opt/opengrc-open-detection/collect_wazuh_ransomware_posture.py` (root, mode 700) |
| Producer config | `/etc/swocts/ransomware-posture.json` on Wazuh manager (root, mode 600; contains Wazuh API and OpenGRC API credentials) |
| Behaviour validation submitter | `docs/operations/open-detection/submit_behaviour_validation.py`; on Wazuh manager `/opt/opengrc-open-detection/submit_behaviour_validation.py` (root, mode 700) |
| Recorded validation runs | `docs/operations/open-detection/validation-runs/`; on Wazuh manager `/opt/opengrc-open-detection/validation-runs/` (root, mode 600) |
| Open detection rules | `docs/operations/open-detection/swocts_open_detection_rules.xml`; installed at `/var/ossec/etc/rules/swocts_open_detection_rules.xml` (root:wazuh, mode 660), includes rules 110421-110424 |
| Scoped active-response validation | `docs/operations/open-detection/wazuh-active-response-validation.conf`; active `<active-response>` block in `/var/ossec/etc/ossec.conf` for rule 110424 only (`firewall-drop`, local, 30s); backup `/var/ossec/etc/ossec.conf.bak-before-ar-validation-20270101` |
| Canary group config | `docs/operations/open-detection/wazuh-canary-pilot-agent.conf`; installed at `/var/ossec/etc/shared/canary-pilot/agent.conf` (includes PowerShell event channels) |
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
     "canary_group": "canary-pilot",
     "canary_dirs": ["/etc/swocts-canary", "C:\\Users\\rob\\OpenGRC-Canary"],
     "manager_ossec_conf": "/var/ossec/etc/ossec.conf",
     "alerts_file": "/var/ossec/logs/alerts/alerts.json",
     "archives_file": "/var/ossec/logs/archives/archives.json",
     "opnsense_agent_name": "Home-OPNFW.swocts.com",
     "opnsense_agent_names": ["Home-OPNFW.swocts.com", "swocts-fw-test"],
     "lab_status_url": "http://172.16.16.96:8099"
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

## Behaviour validation submission

Six controlled tests are recorded through the metadata-only submitter:
canary FIM manager/RTX (evidence **2757**/**2759**, T1565.001, rule 550),
encoded PowerShell on RTX (**2774**, T1059.001, rule 110421), non-elevated
recovery-inhibition attempt on RTX (**2775**, T1490, rule 110422, denied by
permissions), synthetic encryption/rename burst on disposable canary-watch
files (**2776**, T1486, composite rule 110423), and a scoped active-response
containment validation on the Wazuh manager (**2929**, T1110.001, rule 110424:
synthetic invalid-user SSH event from reserved `192.0.2.123`, firewall-drop
block verified and auto-rolled back after 30 seconds). The scorecard now
reports 6 tested/detected behaviours, 100% coverage of the tested set, 100%
decision accuracy and evidence preservation, **process context 2/6**,
**network context 1/6**, **0% full detection context completeness**,
**response effectiveness 100% (1/1)**, detection-to-containment 0.1s
(sample 1) and BDI composite 100% (proposed internal indicator; tiny sample).
See [behavioural-validation-plan.md](behavioural-validation-plan.md) for the
test matrix, caveats, gaps and next controlled behaviours; run
`php artisan opengrc:detection:metrics --json` after each submission.

## Open detection rules and Windows context

`docs/operations/open-detection/swocts_open_detection_rules.xml` (installed at
`/var/ossec/etc/rules/swocts_open_detection_rules.xml`) adds:

- **110421** (level 10, T1059.001): Windows PowerShell classic event 400 with
  an encoded-command switch in `HostApplication`.
- **110422** (level 12, T1490): Windows PowerShell event 400 matching shadow
  copy/backup/recovery inhibition commands.
- **110423** (level 12, T1486): composite syscheck rule - 6+ FIM events within
  60 seconds (not yet agent-scoped; tune if other agents generate FIM bursts).
- **110424** (level 10, T1110.001): controlled containment validation only -
  synthetic invalid-user SSH event from reserved TEST-NET address
  `192.0.2.123`; the only rule wired to the `firewall-drop` active response
  (`wazuh-active-response-validation.conf`, 30-second timeout and automatic
  rollback). Production detection rules remain alert-first.

The `canary-pilot` group config now also collects the `Windows PowerShell`
classic channel and `Microsoft-Windows-PowerShell/Operational`. Classic event
400 gives command-line `HostApplication` context for PowerShell-launched
processes; raw command lines stay in Wazuh archives and are not sent to
OpenGRC. This improves the process context dimension but not identity or
network correlation. Windows 4688 process creation auditing and Sysmon are not
enabled on RTX (non-elevated pilot user), and PowerShell script-block logging
(4104) is not enabled; those remain lab/elevation follow-ups.

## Endpoint canary group

`docs/operations/open-detection/wazuh-canary-pilot-agent.conf` is the reviewed
central config for Wazuh group `canary-pilot`. On 31 December 2026 it was
installed at `/var/ossec/etc/shared/canary-pilot/agent.conf` and assigned to
agent `001` (`RTX`, Windows 11) in addition to `default`; the manager generated
`merged.mg` and the agent synchronized. Central `<directories>` entries are
additive (`Wazuh centralized configuration`), so the agent's local FIM baseline
was preserved. Three controlled changes/restores of
`C:\Users\rob\OpenGRC-Canary\customer-revenue-export.csv` produced Wazuh rule
550 alerts (latest `2026-12-31T20:42:51.660+0000`), and the file was restored
to the original SHA-256. The manager-host canary remains in `/etc/swocts-canary/`.
The group config was later extended with the PowerShell event channels above;
the test lab directory under `C:\Users\rob\OpenGRC-Canary\ransomware-sim-20261231`
was disposable and removed after the synthetic T1486 test, leaving the two
original canary files intact.

## OPNsense telemetry rule

`docs/operations/open-detection/swocts_opnsense_rules.xml` is installed at
`/var/ossec/etc/rules/swocts_opnsense_rules.xml`. It adds local rule `110420`
(level 3, child of built-in pfsense rule `87701`) so OPNsense `filterlog`
blocks generate an alert instead of being silently dropped by Wazuh's default
`no_log` pfSense drop rule; `wazuh-logtest` verified a block event matched
`110420`. Pass/block filterlog events from `swocts-fw-test` and syslog events
from `Home-OPNFW.swocts.com` are already arriving in the Wazuh archives;
the producer measures recent filterlog events and validates the OPNsense agent
is active. Firewall/egress policy review and main-firewall filterlog forwarding
validation remain follow-ups.

## Backup posture

The producer reads the lab-status Proxmox backup summary at
`http://172.16.16.96:8099/api/backups` (read-only, no token) and includes
availability, last/job status, staleness, coverage, retention and age. The SI-4
rule requires healthy coverage/retention; `tamperProtected` and
`restoreVerified` remain `null` until immutable/offline verification and restore
acceptance are measured.

## What was verified on 31 December 2026

- Wazuh manager manager-host canary FIM realtime test triggered rule 550
  (`File modified`, level 7) at `2026-12-31T20:17:20.474+0000`; canary source
  file restored and hash checked intact.
- Wazuh API: 12 managed endpoint agents, 11 active (91.7%); `Home-OPNFW.swocts.com`
  (OPNsense agent 006) active.
- OPNsense Wazuh agent is active; OPNsense firewall/syslog telemetry forwarding
  is not yet tuned/validated and remains a next slice. At that time no automatic
  containment was enabled; as of 1 January 2027 only the scoped rule 110424
  validation active response exists, and production rules remain alert-first.
- First live ransomware-posture snapshot posted at `2026-12-31T20:23:24Z`:
  evidence record **2735**, linked to control `SI-4`, validation rule **45**
  (`ransomware-posture`) evaluated **Effective** on validation **9378** with
  all seven assertions passing (3/3 canary intact, FIM realtime, 91.7% active
  coverage, OPNsense agent active, fresh evidence). Raw alerts and paths stay
  in Wazuh; OpenGRC stores only counts, booleans and timestamps.
- Extended snapshot **2736** posted at `2026-12-31T20:50:20Z`: 3/3 manager
  canary intact, 1 endpoint agent in `canary-pilot`, 2/2 OPNsense agents
  active with 31 recent filterlog events, Proxmox backups 26/26 available and
  healthy (100% coverage, 14-day retention, not stale). Validation rule **45**
  version 2 (16 assertions) evaluated **Effective** on validation **9596**,
  assessment run **134**.
- Cron installed hourly at :25 UTC; log file `/var/log/swocts-ransomware-posture.log`
  is root-only mode 600. A missing trailing newline in
  `/etc/cron.d/swocts-ransomware-posture` had made cron ignore the entry; it was
  fixed on 31 December 2026 and verified with a temporary every-minute run
  (evidence **2777** auto-posted at `21:38:01Z`). The OpenGRC scheduler then
  validated rule 45 automatically at `21:48:22Z` (validation **9822**
  Effective on evidence 2777) and refreshed outcome metric snapshots at
  `21:50:05Z`. The OpenMetadata daily metadata sync cron on VM 1091 had the
  same missing-newline issue and was fixed too.
- Open detection rules **110421–110423** installed and validated live: encoded
  PowerShell rule 110421 alerted at `21:28:11` (latency 1.7s), recovery
  inhibition attempt rule 110422 alerted at `21:28:37` (the attempted shadow
  copy deletion was denied by non-elevated permissions; latency 1.8s), and
  composite FIM burst rule 110423 alerted at `21:31:22` on a synthetic
  encryption/rename of 8 disposable files under the canary watch directory
  (latency 1.8s from script start). The disposable lab files were removed
  afterwards; the two RTX canary files remain intact (SHA-256 `98c5033b...`).
- Validation evidence **2774** (T1059.001), **2775** (T1490 attempt) and
  **2776** (T1486 synthetic encryption/rename burst) were submitted alongside
  **2757**/**2759**; the 31 December scorecard at `2026-12-31T21:32:00Z`
  reported 5 tested/5 detected (100% of the tested set), 100% observability/
  decision accuracy/evidence preservation, process context 2/5 (PowerShell),
  full context completeness 0/5, and response Unknown (0 containment
  attempts). Process telemetry comes from the Windows PowerShell classic
  event 400 command line; 4688/WEF/Sysmon/script-block logging and identity
  correlation remain gaps.

## What was verified on 1 January 2027

- Scoped containment validation rule **110424** installed and
  `wazuh-active-response-validation.conf` active-response configuration added
  to `/var/ossec/etc/ossec.conf` (`firewall-drop`, location local, rule 110424
  only, timeout 30s; backup
  `/var/ossec/etc/ossec.conf.bak-before-ar-validation-20270101`). Production
  detection rules 110420-110423 remain alert-first with no active response.
- Live synthetic test at `2027-01-01T05:23:43Z` (journald invalid-user SSH
  event from reserved `192.0.2.123`): rule **110424** alerted at
  `05:23:44.817Z`; `firewall-drop` inserted INPUT/FORWARD DROP rules for
  `192.0.2.123` by `05:23:44.914Z` (active-response alert rule 651), verified
  at `05:23:44.920Z`, and auto-removed at `05:24:16.009Z` after the 30s
  timeout; `iptables -S` confirmed clean afterwards. Evidence **2929** recorded
  as `manual:wazuh-active-response-firewall-drop-20270101` (T1110.001).
- Scorecard at `2027-01-01T05:24:39Z`: 6 tested/detected, coverage 100% of
  tested behaviours, response effectiveness **100% (1/1)**, containment
  verification 100%, detection-to-containment 0.1s (sample 1), recurrence 0%
  (0/1); context asset 6/6, process 2/6, network 1/6, identity 0/6, full
  context completeness 0/6; BDI components all 100% and composite 100.0%
  (unvalidated internal indicator, tiny sample; read components and
  denominators).
- OpenMetadata automatic daily bundle sync ran at 03:10 UTC on 1 January 2027
  and logged `changed=false` (local bundle matches manifest, release 5.65.104);
  Wazuh posture automation continued hourly (evidence **2911** at 04:25 UTC;
  validation **10734** Effective at 04:45 UTC).

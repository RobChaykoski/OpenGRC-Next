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
| Open detection rules | `docs/operations/open-detection/swocts_open_detection_rules.xml`; installed at `/var/ossec/etc/rules/swocts_open_detection_rules.xml` (root:wazuh, mode 660), includes rules 110421-110429 (110425 inherits from PowerShell Operational grouping rule 91802) |
| Sysmon tuning rules | `docs/operations/open-detection/swocts_sysmon_tuning.xml`; installed at `/var/ossec/etc/rules/swocts_sysmon_tuning.xml` (overwrite rules 92078/92032: exclude `E:\Repos`, `conhost.exe` children and `@opencode` probes) |
| 4688 tuning rules | `docs/operations/open-detection/swocts_4688_tuning.xml`; installed at `/var/ossec/etc/rules/swocts_4688_tuning.xml` (root:wazuh, mode 660; overwrites built-in 67027 to level 0 so Security 4688 process creation does not flood alerts while 110426/110428 stay alert-first) |
| Scoped active-response validation | `docs/operations/open-detection/wazuh-active-response-validation.conf`; active `<active-response>` block in `/var/ossec/etc/ossec.conf` for rule 110424 only (`firewall-drop`, local, 30s); backup `/var/ossec/etc/ossec.conf.bak-before-ar-validation-20270101` |
| Canary group config | `docs/operations/open-detection/wazuh-canary-pilot-agent.conf`; installed at `/var/ossec/etc/shared/canary-pilot/agent.conf` (includes PowerShell event channels, filtered Security 4688 query and optional Sysmon Operational channel) |
| Sysmon config | `docs/operations/open-detection/sysmon-config.xml` (schema 4.91; ProcessCreate + NetworkConnect only); installed with `sysmon64.exe -accepteula -i sysmon-config.xml` on RTX |
| Restic protection probe | `docs/operations/open-detection/restic-protection-probe.sh`; installed at `/usr/local/sbin/restic-protection-probe` on pve3 (root, mode 755), invoked by a restricted forced-command SSH key from the Wazuh manager (`from="172.16.16.5"`) |
| Recovery target pull/freeze scripts (prepared) | `docs/operations/open-detection/recovery-target-pull.sh`, `recovery-protection-probe.sh`, `recovery-target.env.example`, `swocts-recovery-pull.service`, `swocts-recovery-pull.timer`; install on the isolated `backup-target` VM per `recovery-host-rebuild.md` when the rebuilt host is online |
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
     "lab_status_url": "http://172.16.16.96:8099",
     "tamper_probe_host": "172.16.16.98",
     "tamper_probe_user": "root",
     "tamper_probe_key": "/root/.ssh/restic_probe_ed25519",
     "tamper_probe_known_hosts": "/etc/swocts/restic-probe-known_hosts"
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

Eleven controlled tests are recorded through the metadata-only submitter:
canary FIM manager/RTX (evidence **2757**/**2759**, T1565.001, rule 550),
encoded PowerShell on RTX (**2774**, T1059.001, rule 110421), non-elevated
recovery-inhibition attempt on RTX (**2775**, T1490, rule 110422, denied by
permissions), synthetic encryption/rename burst on disposable canary-watch
files (**2776**, T1486, composite rule 110423), a scoped active-response
containment validation on the Wazuh manager (**2929**, T1110.001, rule 110424:
synthetic invalid-user SSH event from reserved `192.0.2.123`, firewall-drop
block verified and auto-rolled back after 30 seconds), three Sysmon-backed
records (**3327**, **3328**, **3365** for T1490/T1059.001, including the first
full four-dimension context), and two 4104/4688 records on RTX (**3636** T1490
rules 110422/110425/110426; **3637** T1059.001 rules 110421/110428/110429).
Scorecard at `2027-01-02T03:03:53Z`: 11 tested/detected behaviours, 100%
coverage of the tested set, 100% decision accuracy and evidence preservation,
**context completeness 9.1% (1/11)** - identity 5/11, asset 11/11, process
7/11, network 2/11 - **response effectiveness 100% (1/1)**,
detection-to-containment 0.1s (sample 1), recurrence 0% (0/1) and BDI
composite 100% (proposed internal indicator; tiny sample). See
[behavioural-validation-plan.md](behavioural-validation-plan.md) for the test
matrix, caveats, gaps and next controlled behaviours; run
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
- **110425** (level 12, T1490): recovery-inhibition command in PowerShell
  Operational 4104 `scriptBlockText` (shadow-copy/backup/recovery tampering);
  inherits from PowerShell Operational grouping rule 91802.
- **110426** (level 12, T1490): same recovery-inhibition command in Windows
  Security 4688 `commandLine`; active when 4688 process-creation auditing is
  enabled on the endpoint (enabled locally on RTX on 2 January 2027).
- **110427** (level 12, T1490): same recovery-inhibition command in Sysmon
  Event ID 1 `commandLine`; active only where optional Sysmon is installed.
- **110428** (level 10, T1059.001) and **110429** (level 10, T1059.001):
  encoded PowerShell command in Security 4688 and Sysmon Event ID 1
  respectively. All new rules are alert-first with no active response.

The `canary-pilot` group config collects the `Windows PowerShell` classic
channel, `Microsoft-Windows-PowerShell/Operational` (including 4104 script
block events), and a Security channel query restricted to `EventID=4688`.
Classic event 400 gives command-line `HostApplication` context; 4104 gives the
decoded script-block context (raw script blocks stay in Wazuh archives and are
not sent to OpenGRC). Local Security 4688 success auditing with command-line
inclusion was enabled on RTX on 2 January 2027 through an elevated `auditpol`
change and `ProcessCreationIncludeCmdLine_Enabled=1`; raw 4688 command lines
and 4104 script blocks stay in Wazuh and are sensitive. Built-in rule **67027**
would alert once per 4688 event, so [`swocts_4688_tuning.xml`](swocts_4688_tuning.xml)
overrides it to level 0; follow-up benign tests confirmed 110425/110426/110428
still alert. Sysmon Event ID 1 supplies identity and process context on RTX;
4688 events supply subject-user identity and command line context. Network
context is still missing on these process/script-only tests, and this is local
endpoint auditing rather than central WEF forwarding.

The containment approval candidate is
[`containment-playbook.md`](containment-playbook.md) (OpenGRC approval request
**APR-00001**, pending independent approval); it does not enable production
active response.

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
availability, last/job status, staleness, coverage, retention and age. It also
reads `/metrics` for the weekly restic check + restore checksum drill
(`lab_secondary_backup_verified_ok`, checksum/gzip failure counts and age) and
runs a restricted forced-command SSH probe. On pve3 (`restic-protection-probe`)
it checks whether the primary restic repository is read-only, immutable or
append-only; once the isolated recovery target is online the producer points
at `recovery-protection-probe` there, which measures the newest verified
immutable recovery copy (`verified`, `protectedCopies`,
`newestProtectedAgeHours`). The SI-4 rule (version 3) requires healthy
coverage/retention, `tamperProtected=true`, `restoreVerified=true` with age
<=192h, checksums >0 and zero checksum/gzip failures. The probe currently
reports `tamperProtected=false` because the pve3 repository is on a writable
ext4 filesystem with no immutable/append-only flag; this is an honest Failed
SI-4 state until the recovery host is built and the prepared pull/freeze
scripts are deployed.
`restoreVerified=true` (age <1h, 35/35 checksums, 0 failures) measured from the
weekly drill. Implementation options and rollback steps are documented in
[`backup-protection-plan.md`](backup-protection-plan.md) (proposal only).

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
  detection rules 110420-110423 and 110425-110429 remain alert-first with no
  active response.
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
- **Backup tamper/restore measurement**: the producer now measures
  `restoreVerified` from lab-status `/metrics` (latest restic check + restore
  checksum drill) and `tamperProtected` through a restricted forced-command SSH
  probe on pve3. Live run at `07:26 UTC` posted evidence **3007**:
  `restoreVerified=true`, age 0.9h, 35/35 checksums, 0 failed/gzip; the probe
  measured the restic repo as read-only=false, immutable=false,
  append-only=false on writable ext4, so `tamperProtected=false`. Migration
  `2027_01_01_010000_extend_ransomware_posture_backup_verification` extended
  SI-4 rule **45** to version 3 (22 assertions); validation **11076** at
  `07:27 UTC` is **Failed**, with 21/22 assertions passing and only
  `backup.tamperProtected` failing. This is the honest state until an
  immutable/offline repository copy or verified tamper-protection control is
  implemented.
- **Windows context rules**: rules **110425** (PowerShell 4104 script-block
  recovery inhibition), **110426**/**110428** (Security 4688 when enabled) and
  **110427**/**110429** (Sysmon Event ID 1) are deployed alert-first;
  the canary-pilot agent config now requests only `EventID=4688` from the
  Security channel and includes `Microsoft-Windows-Sysmon/Operational`.
  Wazuh manager and rules restarted/validated with `wazuh-analysisd -t`; 4104
  events are present in the RTX archive. **Sysmon v15.31 is installed and
  running on RTX** with `sysmon-config.xml` (schema 4.91; ProcessCreate and
  NetworkConnect only; service install/update evidence in
  `C:\Users\rob\Downloads\Sysmon\install-result.log`). Wazuh now receives
  Sysmon event IDs 1 (ProcessCreate) and 3 (NetworkConnect); live rule tests
  at `22:04 UTC` triggered **110427** on a benign `cmd /c echo vssadmin delete
  shadows` process and **110429** on a benign encoded PowerShell process.
  Built-in Sysmon rules `92078`/`92032` were noisy on the OpenCode/tool
  `cmd.exe` launches; local tuning file `swocts_sysmon_tuning.xml` overrides
  those two rules to exclude `E:\Repos`, `conhost.exe` children and
  `@opencode` package-manager probes while retaining the rules elsewhere.
  Security 4688 process-creation auditing/WEF still requires an elevated
  change and was not enabled.
- **Sysmon validation evidence**: submitted metadata-only records **3327**
  (`manual:wazuh-sysmon-recovery-inhibition-20270101`, T1490, rule 110427 +
  110422) and **3328** (`manual:wazuh-sysmon-powershell-encoded-20270101`,
  T1059.001, rules 110421 + 110429). Scorecard at `2027-01-01T22:07:05Z`:
  **8 tested / 8 detected** at that point; a third Sysmon record **3365**
  (`manual:wazuh-sysmon-full-context-20270101`, T1059.001, internal HTTP health
  connection captured by Sysmon event 3) added the first full four-dimension
  context test. Scorecard at `2027-01-01T22:24:40Z`: **9 tested / 9 detected**,
  observability/decision/evidence preservation 100%, context identity **3/9**,
  asset **9/9**, process **5/9**, network **2/9**, full context **1/9
  (11.1%)**, response effectiveness 100% (1/1), BDI composite 100% (unvalidated
  internal indicator, tiny sample). `opengrc:metrics:refresh` ran cleanly
  after submission.
- **Containment playbook candidate**: `containment-playbook.md` is drafted with
  reversible action tiers, rollback/verification and four-eyes rules; OpenGRC
  ApprovalRequest **APR-00001** (requester rob@swocts.com, approver step
  admin@swocts.com) is **pending** and no production automatic active response
  is enabled.

## What was verified on 2 January 2027

- **4688 auditing enabled and Windows context rules validated on RTX**: local
  Security process-creation auditing (`auditpol` Event ID 4688 success, failure
  disabled) and `ProcessCreationIncludeCmdLine_Enabled=1` were enabled through
  an elevated `sudo.exe --new-window` change. The Wazuh agent's filtered
  Security 4688 query then delivered events; rules **110426** (T1490) and
  **110428** (T1059.001) alerted on benign tests.
- **Rule 110425 parent fixed**: it now inherits from PowerShell Operational
  grouping rule **91802** instead of 60000, so 4104 script-block events match.
  A benign PowerShell script containing the recovery-inhibition string
  triggered rules **110422 + 110425 + 110426**; a benign encoded PowerShell
  command triggered **110421 + 110428 + 110429**. Raw telemetry stayed in Wazuh.
- **4688 alert flood tuned**: built-in **67027** emitted a level-3 alert for
  every 4688 event (2,438 alerts in one four-minute interval while the operator
  was running Docker/git). New [`swocts_4688_tuning.xml`](swocts_4688_tuning.xml)
  overrides 67027 to level 0; syntax check and manager restart passed. Two
  follow-up benign tests confirmed 110425/110426/110428 still alert and 67027
  no longer emits per-process alerts. This is local RTX audit policy plus the
  Wazuh agent query, not a central WEF collector subscription.
- **Validation evidence**: submitted metadata-only records **3636**
  (`manual:wazuh-4104-4688-recovery-inhibition-20270102`, T1490, rules
  110422/110425/110426, latency 2.2s upper bound, context identity+asset+process)
  and **3637** (`manual:wazuh-4688-encoded-powershell-20270102`, T1059.001,
  rules 110421/110428/110429, latency 2.2s upper bound, context
  identity+asset+process). Both returned HTTP 201 and were stored under the
  append-only evidence ledger.
- **Scorecard at `2027-01-02T03:03:53Z`**: **11 tested / 11 detected**
  (coverage 100% of the tested set), observability/decision/evidence
  preservation 100%, context identity **5/11**, asset **11/11**, process
  **7/11**, network **2/11**, full context **1/11 (9.1%)**, response
  effectiveness 100% (1/1), containment verification 100% (1/1), recurrence 0%
  (0/1), BDI components all 100% and composite 100% (unvalidated internal
  indicator, tiny sample). `opengrc:detection:metrics --json` and
  `opengrc:metrics:refresh` ran cleanly after submission. Destructive
  T1490/T1070.001 success paths, T1562.001, T1041 and T1021.002 remain lab
  work; none were run on the production workstation.

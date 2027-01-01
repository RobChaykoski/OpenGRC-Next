# Ransomware posture evidence (open detection pilot)

Status: **pilot implemented 31 December 2026** under proposed
[ADR 0080](../decisions/0080-open-detection-and-ransomware-response.md). This
is the first open detection/ransomware slice; it does not claim endpoint EDR or
vendor-certified rollback.

## Boundary

Wazuh, OPNsense, Falco/Tetragon, osquery and Velociraptor own raw telemetry,
host paths, command lines, alerts and response actions. OpenGRC owns the
control, the metadata-only measurement and the validation rule. The producer
never sends file paths, file contents, raw alert lines, usernames, command
lines or credentials.

Two external evidence types are accepted by `POST /api/v1/evidence`:

- `ransomware-posture`
- `endpoint-detection-posture` (reserved for the future Falco/Tetragon,
  osquery/Velociraptor and Wazuh sensor-coverage producer)

## `opengrc.ransomware-posture/v1`

Stable external id: `ransomware-posture:wazuh`. One snapshot per run
supersedes the previous snapshot for the same unit.

```json
{
  "schema": "opengrc.ransomware-posture/v1",
  "platform": "wazuh",
  "canary": {
    "filesConfigured": 3,
    "filesIntact": 3,
    "filesMissing": 0,
    "filesModified": 0,
    "fimRealtime": true,
    "endpointAgents": 1,
    "lastTriggeredAt": "2026-12-31T20:42:51.660+0000"
  },
  "sensors": {
    "agentsTotal": 12,
    "agentsActive": 11,
    "agentsDisconnected": 1,
    "activeCoveragePercent": 91.7
  },
  "opnsense": {
    "agentActive": true,
    "lastSeenAt": "2026-12-31T20:45:19+00:00",
    "agentsConfigured": 2,
    "agentsActive": 2,
    "filterlogEventsRecent": 27,
    "filterlogLastEventAt": "2026-12-31T20:45:20.528+0000"
  },
  "backup": {
    "proxmoxAvailable": true,
    "lastStatusOk": true,
    "jobStatusOk": true,
    "stale": false,
    "coveragePercent": 100.0,
    "covered": 26,
    "total": 26,
    "retentionDays": 14,
    "lastBackupAgeHours": 0.4,
    "tamperProtected": false,
    "tamperProbe": {
      "available": true,
      "readOnly": false,
      "immutable": false,
      "appendOnly": false,
      "tamperProtected": false,
      "probedAt": "2027-01-01T07:16:41Z"
    },
    "restoreVerified": true,
    "restoreVerifiedAgeHours": 0.8,
    "restoreVerifiedAt": "2027-01-01T06:30:28Z",
    "restoreChecksumsTotal": 35,
    "restoreChecksumsFailed": 0,
    "restoreGzipFailures": 0
  },
  "capturedAt": "2026-12-31T20:45:31Z"
}
```

`canary.endpointAgents` counts Wazuh agents in the `canary-pilot` group;
`opnsense.filterlogEventsRecent` counts recent `filterlog` events from the
configured OPNsense agents in the Wazuh archive tail. `backup` reads the
lab-status Proxmox backup summary. `tamperProtected` is measured by a
read-only forced-command SSH probe. On pve3 the existing probe
(`restic-protection-probe.sh`) reports whether the primary restic repository
is on a read-only mount or has the immutable/append-only attribute; after the
isolated recovery target is online, `tamper_probe_host`/key point at
`recovery-protection-probe.sh` on that target, which measures the newest
verified immutable recovery copy (`verified`, `protectedCopies`,
`newestProtectedAgeHours`, `immutable`/`readOnly`/`appendOnly`). It is not
inferred from backup coverage.
`restoreVerified` is measured from lab-status `/metrics` after the weekly
restic check and restore checksum drill (`lab_secondary_backup_verified_ok`,
checksum/gzip failure counts, and verification age); it requires zero failed
checksums, zero gzip failures, non-zero checksums and verification age <=192h.
`tamperProtected` and `restoreVerified` stay `null` if their probes cannot be
reached, never silently inferred.

The OpenGRC external API computes/verifies the SHA-256 over canonical JSON and
stores the record as `status = unknown`. A deterministic validation rule on
control **SI-4** (`pack = ransomware-posture`, version 3) decides the control
state:

- at least one canary file configured, zero missing/modified, FIM realtime on;
- at least one endpoint agent in the canary group;
- at least 80% active Wazuh endpoint-agent coverage;
- primary OPNsense Wazuh agent active, at least one OPNsense agent active and
  recent `filterlog` events present;
- Proxmox backup available, last/job status OK, not stale, >=95% coverage and
  retention >=7 days;
- restic repository tamper protection measured true (read-only, immutable or
  append-only);
- restore verification measured true, age <=192h, checksums >0, zero failed
  checksums and zero gzip failures;
- evidence age at most 2 days.

If either backup protection field is false, the validation result is **Failed**
rather than green; that is the honest state until the repository is made
immutable/offline-protected. On 1 January 2027 evidence **3007** measured
`restoreVerified=true` (0.9h old, 35/35 checksums) and
`tamperProtected=false` (writable ext4 restic repository, no immutable or
append-only flag), so validation **11076** on rule 45 version 3 is **Failed**
with 21/22 assertions passing; only `backup.tamperProtected` failed.

## Producer

`docs/operations/open-detection/collect_wazuh_ransomware_posture.py` runs as
root on the Wazuh manager. It reads the root-only config
`/etc/swocts/ransomware-posture.json`, which holds:

- `wazuh_api`, `wazuh_username`, `wazuh_password` (the read-only `opengrc`
  Wazuh API user);
- `opengrc_url`, `opengrc_token` (client-bound `evidence.write` token created
  for client `wazuh`);
- `wazuh_ca_file` when calling the manager API by IP (the manager's
  `/var/ossec/api/configuration/ssl/server.crt` copied to a root-only path);
- canary directory, manifest, manager `ossec.conf` and alerts file paths;
- `tamper_probe_host`, `tamper_probe_user`, `tamper_probe_key` and
  `tamper_probe_known_hosts` for the restricted forced-command SSH key to pve3
  (`from="172.16.16.5"`, command `/usr/local/sbin/restic-protection-probe`);
- `lab_status_url` for `/api/backups` and `/metrics`.

The cron entry runs hourly at :25 UTC and logs to
`/var/log/swocts-ransomware-posture.log` (mode 600, root only). It prints and
stores only counts/booleans/timestamps; never the API token or password.
Run once manually with `--dry-run` before enabling, and rotate the OpenGRC token
with the producer config together (no token is stored in the repo). The Wazuh
manager's internal DNS stub did not resolve `opengrc.swocts.com`, so its
`/etc/hosts` maps that name to the NPM TLS front `172.16.16.11`; the manager API
is addressed as `https://172.16.16.5:55000` with its certificate as CA.

## Canary FIM pilot

On the Wazuh manager:

- `/etc/swocts-canary/` (mode 700, root) contains three synthetic canary files
  (`finance-q4-board-pack.xlsx`, `board-minutes-2026-12.pdf`,
  `customer-revenue-export.csv`) and `/etc/swocts-canary-manifest.json` holds
  their SHA-256 values.
- Manager `ossec.conf` includes
  `<directories realtime="yes" report_changes="no" check_all="yes">/etc/swocts-canary</directories>`
  in its local `<syscheck>` block. This is the manager-host pilot; rollout to
  endpoints should be a reviewed agent-group change, not an unmanaged edit.
- On 31 December 2026 a controlled modify/restore produced Wazuh rule `550`
  (level 7, `syscheck` modified) at `2026-12-31T20:17:20.474+0000`; the file was
  restored and its manifest hash verified intact.

## Operating checks

```bash
# On the Wazuh manager (root):
sudo /usr/bin/python3 /opt/opengrc-open-detection/collect_wazuh_ransomware_posture.py --dry-run
sudo /usr/bin/python3 /opt/opengrc-open-detection/collect_wazuh_ransomware_posture.py

# On opengrc-prod:
docker compose exec -T -e HOME=/tmp app php artisan opengrc:evidence:validate
```

If Wazuh is unreachable or the producer fails, no new evidence is posted and
the previous snapshot ages out; the rule becomes Unknown/Failed rather than
silently displaying green. Raw alerts remain in Wazuh indexing and retention;
OpenGRC only receives the posture summary.

## Next slices (not built here)

- Canary rollout to endpoint agents through a reviewed Wazuh group, plus a
  Windows/Linux canary test matrix.
- OPNsense firewall/syslog/egress-policy metadata and Suricata/Zeek coverage.
- Falco/Tetragon, osquery/Velociraptor sensor coverage evidence
  (`endpoint-detection-posture`).
- Immutable/offline repository protection (measurement is live and currently
  reports false) and containment exercise timestamps linked to OpenGRC
  approval records once the containment playbook is approved.
- OpenCyberRange exercise validation and MTTD/MTTR metrics.

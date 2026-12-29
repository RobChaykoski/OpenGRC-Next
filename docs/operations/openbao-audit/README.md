# OpenBao audit log rotation and Wazuh shipping

Reference copies of the CT111 (`NGXPM`) log rotation and Wazuh configuration
for the OpenBao file audit device. See `docs/operations/openbao-deployment.md`
for the runtime and key-handling context.

## Files

| File | Installed at | Purpose |
|---|---|---|
| `openbao-audit.logrotate` | CT111 `/etc/logrotate.d/openbao-audit` (mode 644) | Rotate `/opt/openbao/audit/audit.log` daily or at 50 MiB, keep 30 compressed rotations, `copytruncate` (the OpenBao container holds the file open), restart `wazuh-agent` postrotate so logcollector drops its stale offset |
| `openbao_audit_localfile.xml` | Appended to CT111 `/var/ossec/etc/ossec.conf` | Wazuh agent `localfile` reading the audit log as JSON wrapped as `{"openbao": <entry>}` with label `type=openbao_audit` |
| `swocts_openbao_audit_rules.xml` | Wazuh manager `/var/ossec/etc/rules/swocts_openbao_audit_rules.xml` (root:wazuh 660) | Custom rules 110200-110206; base `110200` is archive-only (level 0), the rest alert |

## Rules

| Rule | Level | Trigger |
|---|---|---|
| `110200` | 0 | Any `type=response` OpenBao audit entry (archive-only) |
| `110201` | 5 | Request failed (`response.error` present) |
| `110202` | 10 | Privileged `sys/...` path (`policy`, `auth`, `audit`, `raw`, `rekey`, `rotate`, `generate`, `seal`, `unseal`, `storage`, `config`, `plugins`, `mounts`, `identity`, `namespaces`, `mfa`); MITRE T1098 |
| `110203` | 8 | Root token used (`auth.display_name=root`) |
| `110204` | 7 | KV secret data created, updated, patched or deleted (`secret/...`) |
| `110205` | 6 | Authentication method created, updated or deleted (`auth/...`) |
| `110206` | 12 | Five or more failed requests from the same `request.remote_address` in 120 seconds |

All secret and token values in these audit entries are OpenBao
`hmac-sha256:` values; raw tokens, passwords and secret values are not present.

## Apply and verify

1. On CT111, back up `/var/ossec/etc/ossec.conf`, append the block from
   `openbao_audit_localfile.xml`, install the logrotate file, then
   `systemctl restart wazuh-agent`.
2. Confirm `/var/ossec/logs/ossec.log` contains
   `Analyzing file: '/opt/openbao/audit/audit.log'`.
3. On the Wazuh manager, install the rules file with owner `root:wazuh` mode
   `660`, run `/var/ossec/bin/wazuh-analysisd -t`, then restart
   `wazuh-manager`.
4. Test each rule branch with
   `/var/ossec/bin/wazuh-logtest` using a wrapped audit line, then trigger
   normal OpenBao activity (for example
   `php artisan opengrc:openbao:sync --dry-run` on `opengrc-prod`) and confirm
   `openbao_audit` events appear in
   `/var/ossec/logs/archives/archives.json`.
5. Validate rotation with `logrotate -d /etc/logrotate.d/openbao-audit` and,
   if needed, a forced run; confirm `/opt/openbao/audit/audit.log` stays mode
   `0600` owned by uid/gid `100:101` and that OpenBao keeps writing after the
   truncate.

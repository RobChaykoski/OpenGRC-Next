# Infrastructure posture evidence

Daily lab infrastructure evidence is produced by
`integrations/infra-opengrc/infra_evidence_audit.py` on VM 1088 and
`integrations/backup-opengrc/backup_verification_audit.py` on CT 150. Every
producer sends a canonical-JSON SHA-256 snapshot with a stable id so later
runs supersede earlier snapshots.

## Evidence types

| Type | Stable id | Source | Controls |
|---|---|---|---|
| `backup-verification` | `backup-verification-audit` | weekly restic check/restore drill + Proxmox backup coverage from `lab-status` | CP-9(1), CP-9(2) |
| `identity-posture` | `identity-posture-audit` | Authentik users, tokens, applications | IA-2, AC-2 |
| `asset-inventory` | `asset-inventory-audit` | Scanopy hosts, subnets, sites, daemons | CM-8, PM-5 |
| `monitoring-posture` | `monitoring-posture-audit` | Prometheus active targets and alerts | SI-4 |
| `container-posture` | `container-posture-audit` | Docker inspect summary on VM 1088 | CM-6 |
| `reporting-assurance` | `reporting-assurance-audit` | Reporting health + token-protected `/metrics` | CA-7 |

The producers never include credentials, raw request bodies, URLs with
embedded credentials, or command arguments. Source names are
`Backup verification: <client>`, `Identity posture: <client>`,
`Asset inventory: <client>`, `Monitoring posture: <client>`,
`Container posture: <client>`, and `Reporting assurance: <client>`.

## Payload fields and validation rules

- `backup-verification` (`verdict`, `restic.statusOk`, `restic.resticCheckOk`,
  `restic.restoreVerified`, `restic.checksumsTotal`, `checksumsOk`,
  `checksumsFailed`, `gzipFailures`, `verifiedAgeHours`,
  `proxmox.missingCount`, `jobStatusOk`, `lastStatusOk`, `oldestAgeHours`):
  CP-9(1) requires restic check + checksum/gzip success, verified age ≤192h,
  Proxmox coverage gap 0 and job status OK; CP-9(2) requires
  `restoreVerified=true`, checksums >0 with 0 failed/gzip errors and verified
  age ≤192h. Both require `evidenceAgeDays<=1`.
- `identity-posture` (`identity.activeUsers`, `inactiveUsers`,
  `neverLoggedInHumanUsers`, `tokensTotal`, `expiredTokens`, `testUsers`,
  `superusers`, `applicationsCount`, `authenticatorsCount`): IA-2/AC-2 require
  `verdict=passed`, active users >0, no inactive users, and no never-logged-in
  human users. Expired-token/test-user counts remain visible for follow-up.
- `asset-inventory` (`scanopy.hostsTotal`, `hiddenHosts`, `hostsWithIp`,
  `subnetsTotal`, `sitesTotal`, `daemonsTotal`, `daemonsUnreachable`,
  `latestSeenAgeHours`): CM-8/PM-5 require `verdict=passed`, hosts/subnets >0,
  zero unreachable daemons, latest scan age ≤36h, and evidence age ≤1 day.
- `monitoring-posture` (`monitoring.targetsTotal`, `targetsUp`, `targetsDown`,
  `alertsFiring`, `criticalAlerts`, `warningAlerts`): SI-4 requires
  `verdict=passed`, `targetsDown=0`, `criticalAlerts=0`, `targetsUp>0`, and
  evidence age ≤1 day.
- `container-posture` (`containers.containersTotal`, `runningContainers`,
  `privilegedContainers`, `hostNetworkContainers`, `hostPidContainers`,
  `dockerSocketContainers`, `unpinnedImageContainers`): CM-6 requires
  `verdict=passed`, containers >0, zero privileged and host-network containers,
  and evidence age ≤1 day.
- `reporting-assurance` (`reporting.reportsTotal`, `reportKindsTotal`,
  `reportKindsAvailable`, `reportKindsStale`, `scheduleEnabled`,
  `scheduleLastRunFailed`, `latestReportAgeHours`): CA-7 requires
  `verdict=passed`, all 6 report kinds available and not stale, schedule
  enabled, zero failed schedule runs, latest report age ≤48h, and evidence age
  ≤1 day.

All records are stored with status `unknown`; only validation rules determine
the control outcome.

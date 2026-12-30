# Infrastructure posture evidence

Daily lab infrastructure evidence is produced by
`integrations/infra-opengrc/infra_evidence_audit.py` on VM 1088 and
`integrations/backup-opengrc/backup_verification_audit.py` on CT 150. Every
producer sends a canonical-JSON SHA-256 snapshot with a stable id so later
runs supersede earlier snapshots.

## Evidence types

| Type | Stable id | Source | Controls |
|---|---|---|---|
| `backup-verification` | `backup-verification-audit` | weekly restic check/restore drill + Proxmox backup coverage from `lab-status` `/api/backups` and `/api/backup-devices` | CP-9(1), CP-9(2) |
| `identity-posture` | `identity-posture-audit` | Authentik users, tokens, applications | IA-2, AC-2 |
| `asset-inventory` | `asset-inventory-audit` | Scanopy hosts, subnets, sites, daemons | CM-8, PM-5 |
| `monitoring-posture` | `monitoring-posture-audit` | Prometheus active targets and alerts | SI-4 |
| `container-posture` | `container-posture-audit` | Docker inspect summary on VM 1088 | CM-6 |
| `reporting-assurance` | `reporting-assurance-audit` | Reporting health + token-protected `/metrics` | CA-7 |
| `fleet-posture` | `fleet-posture-audit` | Fleet MDM server version, SSO and host summary | CM-2 |
| `certificate-posture` | `certificate-posture-audit` | Direct TLS checks + Prometheus certificate expiry | SC-17, SC-8 |

The producers never include credentials, raw request bodies, URLs with
embedded credentials, or command arguments. Source names are
`Backup verification: <client>`, `Identity posture: <client>`,
`Asset inventory: <client>`, `Monitoring posture: <client>`,
`Container posture: <client>`, `Reporting assurance: <client>`,
`Fleet MDM posture: <client>`, and `Certificate posture: <client>`.

## Payload fields and validation rules

- `backup-verification` (`verdict`, `restic.statusOk`, `restic.resticCheckOk`,
  `restic.restoreVerified`, `restic.checksumsTotal`, `checksumsOk`,
  `checksumsFailed`, `gzipFailures`, `verifiedAgeHours`, `restic.verifiedAt`,
  `proxmox.missingCount`, `proxmox.jobStatusOk`, `proxmox.lastStatusOk`,
  `proxmox.oldestAgeHours`, `proxmox.schedule`, `proxmox.devicesTotal`,
  `proxmox.devicesCovered`, `proxmox.devicesMissing`, `proxmox.devicesFailed`,
  `proxmox.devicesStale`, `proxmox.devicesNeverBackedUp`, and top-level
  `devices` entries `{vmid, name, status, covered, lastBackupAt,
  lastBackupAgeHours}`): CP-9(1) rule `backup-verification-v2` requires restic
  check + checksum/gzip success, verified age ≤192h, Proxmox coverage gap 0 and
  job status OK, a non-empty per-device payload with zero missing/failed/stale/
  never-backed-up devices, and `evidenceAgeDays<=1`. CP-9(2) requires
  `restoreVerified=true`, checksums >0 with 0 failed/gzip errors and verified
  age ≤192h. Both require `evidenceAgeDays<=1`. The producer posts per-device
  asset posture after the evidence snapshot; see
  [asset-posture.md](asset-posture.md).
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
  `verdict=passed`, at least 6 report kinds all available and not stale,
  schedule enabled, zero failed schedule runs, latest report age ≤48h, and
  evidence age ≤1 day.
- `fleet-posture` (`fleet.version`, `licenseTier`, `orgName`, `ssoEnabled`,
  `hostsTotal`, `hostsOnline`, `hostsOffline`, `hostsMia`, `hostsNew`,
  `hostsMissing30Days`, `hostsLinux`): CM-2 requires `verdict=passed`, a
  reported server version, SSO enabled, zero or more enrolled hosts, and
  evidence age ≤1 day. Zero enrolled hosts is recorded as a deployment gap in
  the evidence payload, not hidden; it does not fail the MDM server check.
- `certificate-posture` (`certificates.checkedHosts`, `validHosts`,
  `validationFailures`, `expired`, `expiringWithin21Days`, `minDaysRemaining`,
  `prometheusTargets`, `prometheusExpired`, `prometheusExpiringWithin21Days`,
  `prometheusMinDaysRemaining`, `hosts`): SC-17 requires at least 6 hosts
  checked, zero validation failures/expired/expiring-within-21-days, minimum
  remaining validity ≥14 days and evidence age ≤1 day. SC-8 requires zero
  validation failures/expired, a non-empty Prometheus probe set with no expired
  or soon-expiring targets, minimum remaining validity ≥14 days and fresh
  evidence. No certificate private key or secret value is included.

All records are stored with status `unknown`; only validation rules determine
the control outcome.

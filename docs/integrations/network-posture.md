# Network posture

Network posture turns a device fact into a control result. A read-only collector
reads a firewall, router or switch and writes one `opengrc.network-posture/v1`
document. OpenGRC stores one append-only evidence record per device and evaluates
versioned rules against the facts. A failed check becomes a finding with the
control owner and due date.

See ADR 0064 for the decision and `config/network_posture.php` for the shipped
rule pack.

## Flow

```
management host: collector (read-only API/SSH)
        |
        +-- normalise identity, config hash, collection status, facts
        v
opengrc.network-posture/v1 JSON  (no raw config, no credentials)
        |
        v
php artisan opengrc:network:ingest document.json
        |
        +-- Asset            resolved by hostname/asset tag, then management IP
        +-- EvidenceRecord   one per device, append-only, hash-verified
        |
php artisan opengrc:network:rules:import
        |
        +-- ControlValidationRule   one per check, versioned, control-linked
        |
php artisan opengrc:evidence:validate
        |
        +-- ControlValidation       per device per check
        +-- Finding                 on Failed, with owner and due date
```

The OPNsense collector is in `tools/network-posture-client/`. It reads a local
`config.xml` and writes the document; see its README for the field mapping and
the `--supported-series` flag. The contract is the interface, so another
vendor's collector can replace it without changing the ingest.

## Contract

```json
{
  "schema": "opengrc.network-posture/v1",
  "capturedAt": "2026-12-03T10:00:00Z",
  "collector": {
    "name": "opengrc-network-posture",
    "version": "0.1.0",
    "rulePack": "stig-opnsense@1.0.0"
  },
  "devices": [
    {
      "identity": {
        "hostname": "edge-fw-01",
        "managementAddress": "10.0.10.1",
        "vendor": "opnsense",
        "model": "OPNsense",
        "os": "OPNsense",
        "osVersion": "24.7.11",
        "serial": "OPN-0001"
      },
      "reachable": true,
      "lastSeenAt": "2026-12-03T09:58:00Z",
      "config": {
        "hash": "sha256:...",
        "capturedAt": "2026-12-03T09:57:00Z",
        "lastChangedAt": "2026-11-28T14:12:00Z",
        "generation": 41
      },
      "collection": {
        "configXml": {"status": "ok"},
        "users": {"status": "ok", "items": 2},
        "firewall": {"status": "ok", "items": 42},
        "ntp": {"status": "ok", "items": 2},
        "syslog": {"status": "ok"},
        "totp": {"status": "ok"},
        "sessionTimeout": {"status": "ok"},
        "firmwareEol": {"status": "ok"}
      },
      "facts": {
        "management": {"telnetEnabled": false, "webGuiHttps": true, "sshEnabled": true, "sshVersion": 2},
        "aaa": {"rootPasswordSet": true, "mfaEnabled": true, "localUsers": 2},
        "hardening": {"idleTimeoutMinutes": 10},
        "logging": {"remoteSyslog": true, "ntpEnabled": true, "ntpServerCount": 2},
        "policy": {"anyAnyPassRules": 0, "ruleCount": 42},
        "firmware": {"version": "24.7.11", "latestVersion": "24.7.11", "current": true, "endOfSupport": false}
      }
    }
  ]
}
```

Rules assert on `facts.*`. A missing path is `Unknown`, never a pass. That is why
the collector must omit a fact it could not read rather than write a default.

### What must not be in the document

- Passwords, API keys, SNMP communities, pre-shared keys or certificate material.
- Raw configuration or firewall rulesets.
- Command lines, environment variables or file contents.

Store the config hash and capture time. Keep the content in Oxidized or the
collector's own store.

## Collector

```bash
python3 tools/network-posture-client/opengrc_network_posture.py \
    --config /conf/config.xml \
    --supported-series 24.7,25.1 \
    --latest-version 24.7.11 \
    --out network-posture.json
```

It reads the file locally, derives only the facts the pack asserts on, and
writes one device. A setting the OPNsense version stores elsewhere is omitted
and becomes `Unknown`; the `collection` map names the gap. It never writes a
password hash, key, pre-shared secret or raw rule.

## PatchMon and agent coverage

Network devices are not PatchMon hosts. PatchMon reads a package agent and its
`security_updates`/`outdated_packages` counters; a firewall has no package
manager and no agent queue. The missed-assets report therefore treats an asset
whose type slug is listed in `agent_deployment.coverage.agentless_asset_types`
(`network-equipment` by default) as agentless:

- it does not ask for a Wazuh or PatchMon agent;
- it asks for a fresh `network-posture` capture instead;
- the PatchMon and Wazuh coverage percentages exclude it.

Firmware lifecycle is the network equivalent of patching. The firmware checks
map to `SI-2`, which links to `CTRL-VULN-001`, so host patch evidence and device
firmware evidence support the same outcome as two separate implementations.
PatchMon keeps covering servers and endpoints.

## Scheduled directory ingest

A collector on the device writes one JSON document. Copy it into the private
drop folder and the scheduler ingests it, or run the command yourself:

```bash
php artisan opengrc:network:ingest:dir --dry-run
php artisan opengrc:network:ingest:dir
php artisan opengrc:network:ingest:dir --path=/srv/drop --limit=50 --json
```

Defaults in `config/network_posture.php`:

| Path | Default |
|---|---|
| Incoming | `storage/app/network-posture/incoming` (`NETWORK_POSTURE_INCOMING_PATH`) |
| Processed | `storage/app/network-posture/processed` (`NETWORK_POSTURE_PROCESSED_PATH`) |
| Failed | `storage/app/network-posture/failed` (`NETWORK_POSTURE_FAILED_PATH`) |

Behaviour:

- Only regular `*.json` files are read. A symlink is skipped, and a file over
  the 10 MB cap is rejected without being parsed.
- A successful file is moved to `processed`; a bad file is moved to `failed`
  with a `.error.txt` sidecar. The command exits non-zero if any file failed.
- A lock stops two runs from processing the same file. A missing incoming
  directory is a no-op, so the schedule can ship before the first device.
- `--dry-run` reads and validates but does not write or move.
- There is no push endpoint. The transport stays the operator's (a mounted
  folder, `scp`, or a collector-host timer).

The scheduler runs it every 15 minutes in `app/Console/Kernel.php`.

## Approved configuration baseline

The capture carries a configuration hash. Approving it records a human decision
that this is the expected configuration; a later capture with a different hash is
drift.

```bash
php artisan opengrc:network:baseline:approve edge-fw-01 \
    --note="Initial hardened build" --user=admin@example.com
php artisan opengrc:network:baseline:list
php artisan opengrc:network:baseline:list --json
```

- One baseline per device external id (`network:<hostname>`). Re-approving
  updates the same row; the approval time and note change.
- The approval is of a hash, not an audit of the configuration. Do not approve a
  configuration nobody reviewed.
- `NET-CFG-001` is `Unknown` until a baseline exists, `Effective` when the hash
  matches, and `Failed` when it differs. It maps through `CM-3` to
  `CTRL-SDLC-001`.
- The page compares the latest hash with the current baseline, so an approval is
  visible immediately; the rule uses the baseline at validation time.
- The schedule runs `opengrc:evidence:validate` daily at 05:45, after collection.

## Reporting boundary

OPNsense reporting is a separate rendering service, not an OpenGRC module or an
OPNsense package. See `docs/integrations/opnsense-reporting.md` and ADR 0071 for
the report-request/report-manifest contract, export formats and handoff rules.

## Page

Open **Discovery → Network posture**. It shows one row per device from its latest
capture: firmware, capture freshness, unreadable collectors, the number of
currently failing checks, and when the configuration last changed. Below the
table, each failing check lists the devices it affects. The page is read-only;
the collector and ingest commands appear only on the empty state, and only to
admins and editors.

A device that stops reporting is shown as stale. A device with no capture is not
on the page at all; the missed-assets report shows it as a network-posture gap.

## Ingest

```bash
# Report devices, asset matches and counts without writing
php artisan opengrc:network:ingest tests/Fixtures/network-posture/opnsense.json --dry-run

# Write evidence
php artisan opengrc:network:ingest /path/to/document.json

# Machine-readable result
php artisan opengrc:network:ingest /path/to/document.json --json
```

Behaviour:

- The schema is checked before any write; an unknown schema is rejected.
- A device is matched to an `Asset` by asset tag, hostname or name. No match
  creates a proposed asset with the hostname and management address, and a note
  to review the owner and criticality. Nothing is approved. A management IP is
  never used to guess an existing asset; an address can be reused, and an
  unreviewed IP-to-asset mapping is worse than a duplicate to reconcile.
- Re-ingesting the same `capturedAt` deduplicates. A new capture appends.
- A duplicate hostname in one document is skipped and counted.
- An empty `devices` array writes one `network:inventory` record with
  `reason = no_devices` and `Unknown` status. An empty estate is not a clean one.
- The source `Network posture` is created disabled. It is a push source; there
  is no connector for the scheduler to pull from.

## Firmware catalogue

The collector can supply `firmware.current` and `firmware.endOfSupport` with
`--latest-version` and `--supported-series`. For a fleet, use the reviewed
catalogue in `config/network_firmware.php` instead:

```php
'opnsense' => [
    'source' => 'https://docs.opnsense.org/releases.html',
    'series' => [
        '24.7' => [
            'latest' => '24.7.11',
            'supported' => true,
            'eol' => null,
            'checked_at' => '2026-12-04',
        ],
    ],
],
```

At ingest, the catalogue fills only the firmware facts the document did not
carry. A fact the collector supplied wins. A vendor or series missing from the
catalogue adds nothing, so the check is `Unknown`; it is never assumed
supported. An elapsed `eol` makes a series unsupported even if `supported` was
left true.

Review the catalogue like any other compliance source: record `checked_at` and
`source`, and update it when the vendor publishes an advisory. The catalogue is
configuration; changing it does not rewrite old evidence records.

```bash
php artisan opengrc:network:firmware:check
php artisan opengrc:network:firmware:check --json
```

The command compares the latest capture per device with the catalogue and lists
current, outdated, unsupported and unknown devices, plus the series missing from
the catalogue. It writes nothing.

## Import rules

The pack targets an imported standard. Import the framework first:

```bash
php artisan opengrc:framework-import --list
php artisan opengrc:framework-import NIST-800-53r5
php artisan opengrc:catalog:sync
php artisan opengrc:catalog:link
```

Then import the pack:

```bash
php artisan opengrc:network:rules:import --dry-run
php artisan opengrc:network:rules:import
php artisan opengrc:network:rules:import stig-opnsense --json
```

A check whose control code is not imported is skipped and named in the output;
it is never attached to a guessed control. A changed check disables the old rule
and creates a new version, so `ControlValidation` keeps the rule version that
produced each result.

Evaluate the imported rules:

```bash
php artisan opengrc:evidence:validate
# or narrow the run to one source by ID
php artisan opengrc:evidence:validate --source=12
```

## Reading the result

| Where | What it shows |
|---|---|
| Evidence browser | One `network-posture` record per device, with facts and config hash |
| Control page | The validation rules, their version, and the latest results |
| Findings | One finding per failed check per device, with owner and due date |
| Assurance matrix | The outcome is `Failed` while any current device fails |
| Outcome card | Evidence freshness, open findings and the owning implementation |

The matrix uses the worst current result across devices, ignoring disabled rule
versions. A fixed device clears its own failure; a different failing device keeps
the outcome failed. An `Unknown` result (a missing fact or an unreachable device)
is shown as the status but is not counted as evidence that the control operates.

The pack records a primary outcome for reporting. Actual coverage follows the
reviewed control links: a logging check maps to `AU-2`, and `AU-2` links to
`CTRL-NET-004`, so the same evidence supports the outcome the control is linked
to, not only the pack's label.

## Adding a vendor

1. Add a pack under `config/network_posture.php` with `standard`, `outcome`,
   `provenance`, `version` and checks.
2. Use the framework's own control identifiers (`CM-6`, `AC-17`, ...), not
   invented ones.
3. Map each fact path to something the collector can read without exporting a
   secret.
4. Add the control-to-outcome link to `config/canonical_control_links.php` if it
   is missing, and run `opengrc:catalog:link`.
5. Import with `--dry-run`, then against a fixture device, before production.

## Security

- The collector uses a read-only account. It must not have write access to the
  device, and its credentials stay on the management host.
- The document is internal operational data: it names devices, addresses and
  configuration facts. It is stored as evidence, not as a public artifact.
- OpenGRC does not fetch a URL supplied by the document. There is no SSRF path
  from ingest.
- The source is disabled because there is no pull connector. Enabling it makes
  `opengrc:doctor` report a missing connector, which is correct.
- A rule pack is executable policy. Review changes like code; do not import an
  unreviewed pack into a production programme.

## Limits

- Configuration compliance is not runtime proof. A configured syslog target does
  not prove logs arrive; a default-deny policy does not prove the path is closed.
  Pair it with detection evidence (ADR 0021) and flow telemetry (ADR 0058).
- The OPNsense collector reads a saved `config.xml`, not live state. A change
  made on the device but not saved or exported is not seen.
- The collector is the coverage boundary. A device it never reads is invisible,
  not compliant. Reconcile scope with NetBox/Ralph and report the unmanaged
  count separately.
- Staleness is not yet shown on a network page. A device that stops reporting
  keeps its last validation until a human notices or a later slice adds the
  report.
- One OPNsense pack ships. Cisco, Juniper, Fortinet and cloud firewalls need
  their own facts and packs.
- A soft-deleted `Asset` with the same asset tag blocks a new proposed asset with
  that tag. Restore or rename the retired row before re-ingesting that device.
- CIS Benchmark text is licensed. Do not paste it into a shared pack; keep a
  licensed local pack in the installation that holds the licence.
- No UI page, scheduled collection or push endpoint in this slice.

# 0064 - Network posture is device facts and versioned rules, not a scanner in OpenGRC

- Status: accepted
- Date: 2026-12-03
- Supersedes: nothing
- Related: ADR 0009 (continuous monitoring), ADR 0013 (curated links),
  ADR 0017 (connector authentication), ADR 0054 (streaming evidence boundary),
  ADR 0058 (flow telemetry), ADR 0062 (posture inventory)

## Context

OpenGRC can show that a network control is documented, owned and evidenced by a
person. It cannot show whether a firewall or switch is configured the way the
control claims. The existing chain already reaches that far: a connector writes
a measurement, a `ControlValidationRule` evaluates it, `ControlValidation`
records the result per asset, and a failure opens a finding.

Two things are missing. There is no network source type or device contract, and
the outcome summary took the latest validation row per outcome. Across a fleet
that means a passing device hides a failing one, and a rule version change leaves
old results in the summary.

The boundary is also already decided. ADR 0058 keeps network collection outside
OpenGRC. ADR 0062 says collection proposes and evidence records; it does not
approve. Device credentials belong on the management host, not in a Laravel
worker.

## Decision

1. **Collection stays outside OpenGRC.** A read-only collector runs on the device
   or a management host, reads a saved OPNsense `config.xml`, and emits one
   `opengrc.network-posture/v1` document. OpenGRC never receives device
   credentials and never opens a path into the management network.

2. **The contract carries facts, not configuration.** Each device has identity,
   reachability, a config hash and capture time, a per-collector status map, and
   normalised facts. Raw configuration, SNMP communities, keys, password hashes
   and pre-shared secrets are out of scope. The config hash detects drift; the
   content stays in the collector. A fact the collector cannot read from this
   OPNsense version is omitted, so the rule is `Unknown`, never a pass.

3. **One evidence record per device.** The ingest command stores a `network-posture`
   record keyed by `network:<hostname>`, resolves or proposes the `Asset` by asset
   tag, hostname or name (never by management IP), and is idempotent on
   `(source, external id, collectedAt)`. Records are append-only like every other
   measurement. The record status is `Unknown` because ingestion is not the
   verdict; a rule is.

4. **Rules are data and versioned.** A rule pack in `config/network_posture.php`
   maps each check to an imported control code and a list of fact assertions.
   `opengrc:network:rules:import` creates enabled rules, skips a check whose
   control has not been imported, and reports it. A changed check disables the
   old rule and creates a new version; history is never edited.

5. **Checks roll up through the canonical catalogue.** `CTRL-NET-001` (boundary),
   `CTRL-NET-002` (device hardening), `CTRL-NET-003` (segmentation) and
   `CTRL-NET-004` (secure management and logging) are added to the catalogue and
   to the frameworks that require them. Imported controls are linked through
   `config/canonical_control_links.php`, reviewed like any other link.

6. **Outcome status is the worst current result, not the last row.** Coverage
   keeps the latest validation per `(rule, device)`, ignores results from disabled
   rule versions, and reports `Failed` if any current device fails, `Unknown` if
   none fails but a rule has no result, and `Effective` only when every current
   unit passes. Device identity is the connector's external id, stored even when
   the record is linked to an Asset, so a later register link is not a new unit.
   An `Unknown` result is visible as the status but does not count as evidence of
   operation or raise confidence to the validation tier.

7. **No benchmark text is redistributed.** DISA STIGs and vendor hardening
   guidance are the default public-domain sources. CIS Benchmarks are licensed;
   a customer who holds a licence may keep a local pack in their own
   installation. The pack records provenance and version.

8. **Existing exceptions apply.** An accepted risk uses `ExceptionRecord` with
   scope and expiry. A rule does not grow a private suppression list.

9. **Network equipment is agentless in coverage reporting.** The asset type slug
   list in `agent_deployment.coverage.agentless_asset_types` (default
   `network-equipment`) keeps a device out of `missing_wazuh`/`missing_patchmon`,
   replaces that gap with `missing_network_posture`/`stale_network_posture`, and
   excludes it from the host-agent percentages. PatchMon remains the host patch
   source. Firmware lifecycle is the network equivalent: the firmware checks map
   through `SI-2` to `CTRL-VULN-001`, alongside host patch evidence.

10. **Firmware lifecycle is a reviewed catalogue, not a per-run flag.**
    `config/network_firmware.php` maps vendor and series to `latest`,
    `supported`, `eol`, `checked_at` and a source. The ingest fills only the
    firmware facts the document did not carry; a collector-supplied fact wins.
    A vendor or series absent from the catalogue stays `Unknown`, and an elapsed
    `eol` makes the series unsupported even if `supported` was left true.
    `opengrc:network:firmware:check` lists current, outdated, unsupported and
    unknown devices plus the series missing from the catalogue.

11. **Configuration drift is measured against a human-approved hash.**
    `network_config_baselines` stores the device external id, the approved
    SHA-256, the approver, the approval time and a note. A person approves the
    latest capture with `opengrc:network:baseline:approve`; re-approving updates
    the same row. Only rules that declare `baseline: true` are enriched before
    evaluation with `config.drift`; a device with no baseline is `Unknown`. The
    baseline is an approval of a hash, not an audit of the configuration. A
    changed hash fails `NET-CFG-001`, which maps through `CM-3` to
    `CTRL-SDLC-001`. The page compares the latest hash with the current baseline
    so an approval is visible immediately.

## Consequences

- A failing device becomes a failed validation and a finding with the control
  owner and due date; fixing it resolves the finding and clears the check.
- The assurance matrix stops reporting a network outcome as covered because the
  last device to report passed.
- A network device is no longer reported as missing a Wazuh or PatchMon agent.
  It is reported as missing a fresh network-posture capture, and the host-agent
  percentages are computed over agent-capable assets only.
- Firmware checks work fleet-wide from one reviewed catalogue. A stale or
  incomplete catalogue produces visible failures or `Unknown`, never a pass.
- A configuration change after approval is drift and opens a finding. A device
  with no approved baseline is `Unknown`, not approved by default.
- The collector is the coverage boundary. A device it never reads is invisible,
  not compliant. The absence of a device is a scope question for NetBox/Ralph,
  not a pass.
- Config compliance is not runtime proof. "Syslog configured" does not prove
  logs arrive; that is detection evidence (ADR 0021). "Default deny" does not
  prove the path is closed; that is flow telemetry (ADR 0058).
- The network posture page is read-only and device-focused. Documents arrive
  through a scheduled private-directory ingest; a push endpoint and a second
  vendor pack are later slices.
- A rule pack is a piece of software. Pin its version, test it against a fixture
  device, and expect a vendor OS upgrade to require a new pack version.

## Alternatives considered

- **Poll devices from an OpenGRC connector.** Rejected: it puts device
  credentials and management-network reachability in the web application, and
  repeats the coupling ADR 0058 rejected.
- **Store the raw configuration as evidence.** Rejected: configurations carry
  credentials and secrets. Store facts, a hash and a timestamp; keep content in
  Oxidized or the collector.
- **Let the collector emit pass/fail verdicts only.** Rejected: OpenGRC could
  not re-evaluate history when a rule changed, and the collector would become
  the control authority. Facts plus OpenGRC-side assertions keep the decision in
  the GRC system.
- **Take the latest validation row per outcome.** Rejected: it is last-writer
  wins across a fleet and hides a failing device.
- **Create a `NetworkDevice` model.** Rejected for this slice: the register
  already has `Asset` with a `Network Equipment` type. Device-specific facts
  belong in the evidence payload; a separate model is a later decision if the
  register needs it.

## References

- `config/network_posture.php` - the OPNsense pack and its provenance
- `config/network_firmware.php` - the reviewed firmware lifecycle catalogue
- `tools/network-posture-client/` - the local `config.xml` collector
- `docs/integrations/network-posture.md` - contract, ingest and rule runbook
- `app/Services/Network/NetworkPostureIngestor.php` - ingest
- `app/Services/Network/NetworkPostureDirectoryIngestor.php` - scheduled directory ingest
- `app/Services/Network/NetworkPostureReport.php` - device and failing-check view
- `app/Services/Network/NetworkConfigBaselineService.php` - approve and compare hashes
- `app/Models/NetworkConfigBaseline.php` - the approved baseline record
- `app/Filament/Pages/NetworkPosture.php` - the read-only page
- `app/Services/Assets/AgentCoverageReport.php` - agentless device scoping and posture coverage
- `config/agent_deployment.php` - the agentless type list and posture freshness window
- `app/Services/Evidence/ControlValidator.php` - rule evaluation
- `app/Services/Scoping/CanonicalOutcomeCoverage.php` - worst-of aggregation
- ADR 0009, 0013, 0017, 0054, 0058, 0062

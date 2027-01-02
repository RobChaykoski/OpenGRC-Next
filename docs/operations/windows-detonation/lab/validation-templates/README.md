# Metadata-only validation templates (WINDET lab)

These are **unfilled** `opengrc.behaviour-detection-validation/v1` records for
the five lab behaviours. They contain no raw commands, paths, logs or
credentials. Copy one per reviewed run and replace only the metadata:

- `test.executedAt` — the actual UTC start time (`YYYY-MM-DDTHH:MM:SSZ`).
- `test.id` — keep the stable id for a behaviour if a repeat run should
  supersede the previous record; use a new short id for a distinct test case.
- `telemetry.expectedSources` / `observedSources` — short tokens such as
  `wazuh`, `sysmon`, `windows-eventlog`, `lab-sensor`, `suricata`. List only
  what actually produced telemetry for the run.
- `telemetry.context` — set each boolean from what the reviewed evidence
  contains: `identity`, `asset`, `process`, `network`.
- `detection.result` — `detected`, `partial`, `missed` or `unknown` (keep
  `unknown` until the telemetry is reviewed; do not claim detection from a
  tool being installed).
- `detection.ruleIds` — identifiers only, e.g. `wazuh:110422`; no log lines.
- `investigation` / `response` — set from the reviewed run; omit or leave
  `null` where the expected outcome was not known.
- `evidence.preserved` — `true`/`false` once lab artefact hashes are recorded;
  optional `artifactHashes` must be `sha256:<64 hex>`.

Validate before submission (no token or config needed):

```bash
python3 docs/operations/open-detection/submit_behaviour_validation.py \
  docs/operations/windows-detonation/lab/validation-templates/<file>.json --dry-run
```

The templates are intentionally `unknown`/unverified until a real run is
reviewed. See the parent `README.md` and
`docs/integrations/behaviour-detection-validation.md` for the contract.

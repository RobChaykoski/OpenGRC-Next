# Posture client and inventory ingestion

The posture client collects the facts a host can prove about itself and writes
one `opengrc.posture/v1` JSON document. OpenGRC turns that document into
**proposed** Application and AI model entries, linked to the asset, with the
document stored as evidence.

See ADR 0062 for the decision and `tools/posture-client/README.md` for the
collector itself.

## Flow

```
host: opengrc-posture -> /var/lib/opengrc-posture/inventory.json
        |  (operator copies the file)
        v
OpenGRC: php artisan opengrc:posture:ingest inventory.json
        |
        +-- Asset          resolved or created from asset.identifier
        +-- Applications   status Discovered, source posture, linked to the asset
        +-- ModelArtifacts status Proposed, provenance unverified, linked to the asset
        +-- Evidence       one posture-inventory record, append-only
```

The client does not upload anything. That is deliberate: an authenticated push
endpoint is a separate change.

## Ingest

```bash
php artisan opengrc:posture:ingest /path/to/inventory.json --dry-run
php artisan opengrc:posture:ingest /path/to/inventory.json
```

| Option | Meaning |
|---|---|
| `--dry-run` | Report the asset, application and model counts without writing |
| `--json` | Machine-readable result |

The command is idempotent. Applications match on `(source, external_key)` and
models on `(asset_id, external_key)`; a repeat updates the last-seen timestamps
and, while the model is still Proposed, its size and digest.

## What it creates

| Record | Status | Notes |
|---|---|---|
| `Asset` | — | Created from the hostname when no asset matches; owner and criticality stay empty |
| `Application` | Discovered | No owner or vendor until a person assigns them; linked to the asset |
| `ModelArtifact` | Proposed | `provenance_status = unverified`; no tensor data or file content |
| `EvidenceRecord` | Unknown | `posture-inventory`; the whole document, hash-verified and append-only |

Re-running never overwrites a reviewed application name, status or owner, and
never approves a model.

## Reading an inventory

Every collector writes its own result to `collection`:

```json
"collection": {
  "systemd":    {"status": "ok", "items": 14},
  "docker":     {"status": "unavailable", "reason": "no docker socket"},
  "ollama":     {"status": "ok"},
  "modelFiles": {"status": "ok", "items": 8},
  "packages":   {"status": "skipped", "reason": "--no-packages"}
}
```

`ok` means the collector ran. `unavailable`, `error` and `skipped` mean the
result is **unknown**, not empty. A host whose Docker socket is unreadable has
no container inventory, not zero containers; a failed `dpkg-query` is a coverage
gap, not a package count of zero. Read `collection` and `capturedAt` before
treating an empty list or an old document as clean.

## Reviewing

- **Applications**: open the Application, assign an owner and vendor, then move
  the status from Discovered to Approved, Limited or Rejected.
- **AI models**: open the model artifact, verify provenance and hash, then use
  the existing approval action. A pickle artifact still cannot be approved.
- **Evidence**: the inventory record is in the evidence browser under the
  `Posture inventory` source.
- **Coverage**: the **Host posture** section on the Data posture page shows the
  latest capture per asset, hosts that stopped reporting, unreadable collectors
  and records still awaiting review. It derives these counts; it does not score
  the host.

## Limits

- One file at a time; there is no directory watch or scheduled pull yet.
- The client's model list is metadata only. A model is not approved because it
  was found.
- A port or a data directory is a candidate, not proof that the application
  runs or is supported.
- The inventory carries hostnames, application names, model names and paths.
  Treat the JSON as internal operational data, not as a public artifact.

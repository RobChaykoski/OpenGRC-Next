# OpenGRC posture client

A read-only collector that turns one Linux host into the JSON the GRC registers
need. It is stdlib-only Python 3.9+ so it can be copied to a host and run
without a package index.

The contract is versioned as `opengrc.posture/v1`. It is deliberately small and
stable; fields are added, not renamed.

## What it collects

| Section | Source | Maps to |
|---|---|---|
| `asset` | hostname | `Asset.name` / `Asset.hostname` |
| `host` | `/etc/os-release`, kernel, arch, machine id | Asset OS fields and evidence metadata |
| `applications` | systemd running units, Docker containers (if the socket exists), listening ports from `/proc/net`, known data directories | `Application` (proposed) |
| `aiRuntimes` | loopback `GET :11434/api/version` and `/api/tags` | AI runtime evidence, `Application` |
| `aiModels` | Ollama tags and model files under the configured roots | `ModelArtifact` (proposed, unverified) |
| `software` | `dpkg-query` (Debian/Ubuntu), capped | Software inventory / SBOM cross-check |

## Unknown is not zero

Every collector reports its own state in `collection`:

```json
"collection": {
  "systemd": {"status": "ok", "items": 14},
  "docker": {"status": "unavailable", "reason": "no docker socket"},
  "packages": {"status": "error", "reason": "dpkg-query failed"}
}
```

`ok` means the collector ran. `unavailable`, `error` and `skipped` mean the
result is **unknown**, not empty: a host with an unreadable package database has
no package inventory, not zero packages; a Docker socket the client cannot open
is a coverage gap, not "no containers". Consumers must read this map before
treating an empty list as clean, and must read `capturedAt` before treating old
data as current.

## What it never collects

- file contents, environment variables, command lines, credentials or tokens
- package file hashes (that belongs to an SBOM tool)
- target identities or user data
- anything from a non-loopback network service

The only network call is `http://127.0.0.1:11434`, the local Ollama API.

## Usage

```bash
python3 posture_client.py --pretty > inventory.json
python3 posture_client.py --output /var/lib/opengrc-posture/inventory.json
```

Options:

| Flag | Meaning |
|---|---|
| `--output PATH` | Write to a file instead of stdout |
| `--pretty` | Indent the JSON |
| `--no-packages` | Skip the package inventory |
| `--max-packages N` | Cap the package list (default 500) |
| `--max-model-files N` | Cap model-file discovery (default 50) |
| `--model-root DIR` | Repeatable; defaults to `~/.ollama/models`, `/usr/share/ollama/.ollama/models`, `~/.cache/huggingface` |

## GRC mapping

The consumer must treat every entry as **discovered**, not approved.

| Payload | Register | Rule |
|---|---|---|
| `applications[].key` | `Application` external key | Idempotency key, unique per asset |
| `applications[].name` | `Application.name` | Fill when creating; never overwrite a reviewed name |
| `applications[].kind` | `Application.notes` / evidence | `systemd-service`, `docker-container`, `listening-port`, `data-directory` |
| `applications[].confidence` | evidence | A port is a candidate; a data directory is a stronger signal |
| `aiModels[]` | `ModelArtifact` | `status = proposed`, `provenance_status = unverified` |
| `aiModels[].sizeBytes`, `digest` | `ModelArtifact` | Identity and content evidence; no tensor data |
| `aiRuntimes[]` | evidence + `Application` | Runtime name, port, version, model count |
| `host` | `Asset` | Hostname is the asset identifier the evidence ingestor resolves |

Promotion to Approved is a human decision and is never set by the client.

## Install as a timer

```bash
install -m 0755 posture_client.py /usr/local/bin/opengrc-posture
install -d -m 0750 /var/lib/opengrc-posture
install -m 0644 deploy/opengrc-posture.service /etc/systemd/system/
install -m 0644 deploy/opengrc-posture.timer /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now opengrc-posture.timer
```

The timer writes `/var/lib/opengrc-posture/inventory.json`. Ingest it with
`php artisan opengrc:posture:ingest path/to/inventory.json` (see
`docs/integrations/posture-client.md`). The client does not POST anything yet.

## Tests

```bash
cd tools/posture-client
python3 -m unittest discover -s tests
```

## Limits

- Docker is only visible when `/var/run/docker.sock` exists and the caller can
  read it.
- Package inventory is Debian/Ubuntu only; other distributions report a count of
  zero until a collector is added.
- The sensitive-data scanner (OpenDLP detectors) is not part of this client.
  Findings are a separate payload type so a posture scan never becomes a content
  scan by accident.
- Windows and macOS are not supported by this version.

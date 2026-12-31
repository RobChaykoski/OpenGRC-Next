# OpenGRC endpoint management agent

Go scaffold for the first-party endpoint management agent (updates, patches,
software inventory, software/configuration compliance and evidence). Remote
support and ZTNA are out of scope. See
`../docs/integrations/endpoint-agent.md` and ADR 0076.

Build:

```bash
cd agent
go build ./cmd/opengrc-agent
```

Cross-platform unsigned pilot artifacts (CycloneDX 1.5 SBOM, release manifest
and `SHA256SUMS`) are built with:

```bash
cd agent
bash scripts/build-release.sh --allow-unsigned-pilot
```

Production signing is a separate release gate (ADR 0079); the script refuses
to run without the explicit unsigned pilot flag and labels the manifest
`unsigned-pilot`.

The module uses only the Go standard library (Go 1.27+ for `crypto/mldsa`).
Policy bundles are Ed25519-signed; evidence is posted to OpenGRC
`POST /api/v1/agent/evidence` as canonical JSON with SHA-256. The agent
enrolls with hybrid Ed25519 + ML-DSA-65 device keys, stores credentials with
DPAPI (Windows) or mode 0600 (Unix), renews before the 24 h token expiry with
proof of possession, and processes approved structured update jobs (Windows
Update GUIDs, exact winget/apt/dnf/brew package or formula ids and
softwareupdate labels), enforcing the maintenance window and reporting
metadata-only results. It never reboots automatically.
Linux builds support structured `apt` and `dnf` update jobs; macOS builds
support `brew` and `softwareupdate`; other platforms fail closed. Package
installation and service packaging for those platforms remain release work.

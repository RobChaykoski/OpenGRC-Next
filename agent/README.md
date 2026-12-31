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

The module uses only the Go standard library (Go 1.27+ for `crypto/mldsa`).
Policy bundles are Ed25519-signed; evidence is posted to OpenGRC
`POST /api/v1/agent/evidence` as canonical JSON with SHA-256. The agent
enrolls with hybrid Ed25519 + ML-DSA-65 device keys, stores credentials with
DPAPI (Windows) or mode 0600 (Unix), renews before the 24 h token expiry with
proof of possession, and processes approved structured update jobs (Windows
Update GUIDs and exact winget package ids), enforcing the maintenance window
and reporting metadata-only results. It never reboots automatically.
Non-Windows builds report update application as unsupported until Linux/macOS
adapters land.

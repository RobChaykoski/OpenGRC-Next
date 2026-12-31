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

The module uses only the Go standard library. Policy bundles are
Ed25519-signed; evidence is posted to OpenGRC `POST /api/v1/evidence` as
canonical JSON with SHA-256. `once` and `run` also process approved structured
update jobs (Windows Update GUIDs and exact winget package ids), enforce the
maintenance window on the client, report metadata-only results, and never
reboot automatically. Non-Windows builds report update application as
unsupported until Linux/macOS adapters land.

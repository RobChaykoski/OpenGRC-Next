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
canonical JSON with SHA-256. Phase 1 is read-only (inventory + compliance);
structured update jobs land in the next phase.

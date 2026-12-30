# Package and code review — 30 December 2026

## OpenGRC

- `composer audit --locked`: clean.
- `php scripts/check-licenses.php`: passed for 182 production dependencies.
- `npm audit --omit=dev`: 0 production vulnerabilities (9 prod / 91 total
  dependencies).
- Pint, PHPStan: clean; migration manifest regenerated; 206 migrations match;
  schema snapshot updated. Data-only migrations added Fleet, certificate
  posture (SC-17/SC-8) and endpoint-DLP (SC-7) rules and retired the exact-six
  reporting rule in favour of `>=6`.
- New code paths are covered by `OpenBaoCheckoutTest` (5), `AssetPostureApiTest`
  (2), `EvidenceIngestionApiTest` (including `fleet-posture`), catalog
  connector/sync tests, and navigation/doctor tests.
- Live verification: manual OpenBao checkout request -> independent admin
  approval -> one-use claim succeeded; the issued token read only the approved
  secret path (HTTP 200) and a different path returned 403. The audit shipper
  classified the events as `manual_authorized` and `manual_unapproved` in
  OpenGRC.
- Dependency rule kept: no `composer update`/`npm install` in this change.

## OpenDiscoveryEngine (ODE) and endpoint agent

- Full suite: 104 passed (`pytest`), including pre-movement allow/warn/block,
  agent-token scope, tenant isolation, checksum/API validation, version
  negotiation and the `endpoint-dlp.summary` integration event (verifies the
  canonical digest and that filenames/content/match values never enter the
  payload).
- Endpoint agent is stdlib-only Python, version `1.0.0`, single-file zipapp
  buildable via `service/scripts/package_endpoint_agent.py`; distributed and
  updated through Fleet MDM, not manual copying.
- Windows test build: `service/scripts/windows/endpoint_premove.cs` compiles to
  `service/dist/opengrc-endpoint-premove.exe` (11,264 bytes, SHA-256
  `078A011544F5F05E34EEE1DBA3F11634437317F56C758884AD8B8EF793E32A70`). Local
  tests against the rebuilt ODE API returned `allow` for clean text (exit 0),
  `warn` for an email (exit 0), `block` for SIN/card text (exit 2, detectors
  `ca_sin,credit_card`), `warn` for an email CSV file (exit 0), and fail-closed
  exit 3 for unsupported `.exe` input. The build output is gitignored, not
  committed.
- Version handshake: agent sends `X-Agent-Version`; `GET
  /api/v1/agent/protocol` advertises `protocol_version` and
  `minimum_agent_version`; `DISCOVERY_AGENT_MIN_VERSION` allows a controlled
  426 upgrade gate. See `docs/architecture/agent-update-policy.md`.
- Python dependency review: current ranges pin FastAPI 0.115 / Starlette 0.46 /
  SQLAlchemy 2.0 / Uvicorn 0.30; newer major/minor releases exist (FastAPI
  0.170, Starlette 1.x, SQLAlchemy 2.1, Uvicorn 0.58). Do **not** bump them in a
  feature PR; schedule a dedicated ODE upgrade PR with full test/Compose and
  Alembic verification.

## Reporting and consolidated evidence

- Reporting tests: 51 passed in the built image (offline, hardened flags).
- New Scanopy change tracking and Authentik login/password-reset reporting added;
  OpenGRC pagination corrected from 200 to API cap 100.
- `infra_evidence_audit.py` now posts seven streams: identity, asset inventory,
  monitoring, container, reporting assurance, Fleet MDM posture and certificate
  posture. The reporting-assurance collector accepts the current 13 report kinds
  (instead of hardcoding six), and the OpenGRC rule was versioned to `>=6`
  kinds all available and fresh. Live run: all seven accepted (201) with zero
  errors; reporting-assurance, fleet-posture and certificate-posture passed
  validation. Certificate posture checks 8 TLS endpoints directly plus 29
  Prometheus expiry probes; minimum remaining validity 33 days direct /
  52 days Prometheus at run time.
- Reporting + infra-opengrc changes committed on `E:\Repos\Dashy` at `f27dcce`
  without touching unrelated dirty files.
- Topology/capacity note: no new bottleneck was found in the small local
  path; the heaviest operations are the OpenMetadata catalog sync (489 active
  rows, one transaction) and reporting generation (194 reports retained,
  health `/api/health` responds). Scheduled work is staggered: ingestion 03:00,
  backup 03:30, classification Sun 03:45, OpenGRC sync 04:15, infra evidence
  16:40. Keep an eye on `FasterContainers` disk and the reporting archive
  (30-day retention) before adding more report kinds.
- No new third-party dependency was added.

## Supply-chain/update checklist

- Keep Docker images tagged to an explicit version (or digest) and review
  updates deliberately; do not use `latest` for production services.
- Keep lockfiles (`composer.lock`, `package-lock.json`, Python requirements
  ranges) committed and reviewed; update in a dedicated PR with audit output.
- Generate SBOM after dependency changes (`php generate-sbom.php` for OpenGRC;
  Fleet/Registration of endpoint package SHA-256 for ODE agents).
- Never log, print or commit tokens, `.env`, database dumps or private keys.

# Package and code review — 30 December 2026

## OpenGRC

- `composer audit --locked`: clean.
- `php scripts/check-licenses.php`: passed for 182 production dependencies.
- `npm audit --omit=dev`: 0 production vulnerabilities (9 prod / 91 total
  dependencies).
- Pint, PHPStan: clean; migration manifest regenerated; 203 migrations match;
  schema snapshot updated.
- New code paths are covered by `OpenBaoCheckoutTest` (5), `AssetPostureApiTest`
  (2), catalog connector/sync tests, and navigation/doctor tests.
- Dependency rule kept: no `composer update`/`npm install` in this change.

## OpenDiscoveryEngine (ODE) and endpoint agent

- Full suite: 103 passed (`pytest`), including pre-movement allow/warn/block,
  agent-token scope, tenant isolation, checksum/API validation and version
  negotiation.
- Endpoint agent is stdlib-only Python, version `1.0.0`, single-file zipapp
  buildable via `service/scripts/package_endpoint_agent.py`; distributed and
  updated through Fleet MDM, not manual copying.
- Version handshake: agent sends `X-Agent-Version`; `GET
  /api/v1/agent/protocol` advertises `protocol_version` and
  `minimum_agent_version`; `DISCOVERY_AGENT_MIN_VERSION` allows a controlled
  426 upgrade gate. See `docs/architecture/agent-update-policy.md`.
- Python dependency review: current ranges pin FastAPI 0.115 / Starlette 0.46 /
  SQLAlchemy 2.0 / Uvicorn 0.30; newer major/minor releases exist (FastAPI
  0.170, Starlette 1.x, SQLAlchemy 2.1, Uvicorn 0.58). Do **not** bump them in a
  feature PR; schedule a dedicated ODE upgrade PR with full test/Compose and
  Alembic verification.

## Reporting

- Reporting tests: 51 passed in the built image (offline, hardened flags).
- New Scanopy change tracking and Authentik login/password-reset reporting added;
  OpenGRC pagination corrected from 200 to API cap 100.
- No new third-party dependency was added.

## Supply-chain/update checklist

- Keep Docker images tagged to an explicit version (or digest) and review
  updates deliberately; do not use `latest` for production services.
- Keep lockfiles (`composer.lock`, `package-lock.json`, Python requirements
  ranges) committed and reviewed; update in a dedicated PR with audit output.
- Generate SBOM after dependency changes (`php generate-sbom.php` for OpenGRC;
  Fleet/Registration of endpoint package SHA-256 for ODE agents).
- Never log, print or commit tokens, `.env`, database dumps or private keys.

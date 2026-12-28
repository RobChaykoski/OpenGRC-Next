# Supported Versions and Upgrade Policy

This document is the contract between the OpenGRC codebase and the environment it
runs in. It exists so that "it works on my machine" stops being an upgrade
strategy.

`versions.yaml` is the machine-readable baseline. This page explains the policy
behind it and what to do when a component moves.

## What "supported" means

A version is supported when all three are true:

1. It is a stable, generally available release (no alpha, beta, RC, or nightly).
2. It is still maintained upstream, or is deliberately frozen with a documented
   reason.
3. It is covered by this repository's test suite and a manual smoke test of login,
   navigation, and one write operation.

We do **not** mean "the newest possible version of everything". The target is the
newest release that satisfies the three conditions together.

## Supported baseline

| Tier | Component | Floor | Tested against | Notes |
|---|---|---|---|---|
| Runtime | PHP | 8.4 | 8.4, 8.5, 8.6 | 8.3 and below are unsupported; Laravel 13 requires 8.4+. PHP 8.4 active support ends 31 Dec 2026; security fixes continue to 31 Dec 2028. The production and test container images run PHP 8.6 |
| Runtime | Composer | 2.11 | 2.11 | Composer 2.9 and older are out of security support |
| Runtime | Node.js | 22.12 | 24 LTS, 26 LTS | Node 20 reached EOL on 30 Apr 2026. Node 22 is in maintenance until 30 Apr 2027, Node 24 until 30 Apr 2028, and Node 26 is Active LTS until 30 Apr 2029 |
| Runtime | npm | 10 | 11 | npm 9 shipped with EOL Node 20; Node 22.12+ bundles npm 10+ |
| Data | SQLite | 3.35 | bundled with PHP | Default for dev and small installs |
| Data | MySQL | 8.4 | 8.4 (CI) | 8.0 reached EOL on 30 Apr 2026; 8.4 is the current LTS |
| Data | MariaDB | 10.11 | 10.11 (CI) | 10.6 reached EOL on 6 Jul 2026; 10.11 is supported to Feb 2028 and 11.4 is the current LTS |
| Data | PostgreSQL | 15 | 15 (CI) | 14 reached EOL on 12 Nov 2026 |
| Backend | Laravel | 13.x | 13.49 | Locked by `composer.lock`; bug fixes through Q3 2027, security fixes to 17 Mar 2028 |
| Backend | Filament | 5.x | 5.12.7 | Current major; Livewire 4 required. Upgrades still need panel and plugin smoke tests |
| Backend | Livewire | 4.x | 4.4.13 | Required by Filament 5; endpoint prefix is `/livewire-{hash}/` |
| Backend | nwidart/laravel-modules | 13.x | 13.7 | 11.x and older have no security support; the package major tracks Laravel 13 |
| Backend | spatie/laravel-permission | 8.x | 8.6.7 | Legacy migration dependency only (ADR 0007) |
| Build | Vite | 8.x | 8.4.6 | |
| Build | Tailwind CSS | 4.x | 4.3.5 | CSS-first configuration |

### EOL review — 27 December 2026

`last_reviewed` in `versions.yaml` records the date of the last upstream EOL
check. Every component in the tested baseline was supported on that date. The
next dates that force action:

- **31 Dec 2026** — PHP 8.4 moves to security-only support until 31 Dec 2028.
- **30 Apr 2027** — Node.js 22 reaches end of life. Drop it from
  `versions.yaml` and the CI matrix before then.

Filament 4 and Livewire 3 were upgraded to Filament 5.12.7 and Livewire 4.4.13
on 27 December 2026, ahead of the Filament 4 bug-fix sunset on 15 January 2027.
The Livewire 4 endpoint prefix is `/livewire-{hash}/`; firewall, WAF and proxy
rules that matched `/livewire/` must account for the hashed prefix.

The same review moved the remaining backend majors: Guzzle 8.9.1, PHPUnit
13.5.6, CycloneDX Composer plugin 7.0.0, `commentions` 1.0.6,
`filament-language-switch` 5.1.0 and `filament-activity-log` 3.1.3. OpenSpout
remains on 4.33.1 because Filament 5's exporter still constrains it to 4.x.

The runtime and data floors were also refreshed after their upstream EOL dates:
Composer 2.11 (2.5 was out of support), npm 10 (shipped with Node 22+), MySQL
8.4 LTS (8.0 EOL 30 Apr 2026), MariaDB 10.11 (10.6 EOL 6 Jul 2026) and
PostgreSQL 15 (14 EOL 12 Nov 2026). The Docker Compose stack and the MySQL CI
job now run MySQL 8.4. The review also fixed two MySQL-only migration issues
(an index identifier over 64 characters and a `utf8mb4` unique index over the
3072-byte limit) and removed the PHPUnit XML overrides that had been forcing the
MySQL CI preset back onto SQLite. CI actions were moved to Node 24-compatible
releases after GitHub removed the Node 20 Actions runtime: checkout v7, cache
v6, upload-artifact v7, setup-node v7, setup-buildx v4, build-push v7 and
Trivy action v0.36.0. PHP 8.6 was added to the test matrix and both container
images after a full suite pass on PHP 8.6.1 and successful image builds on
PHP 8.6.

**Browser smoke — 28 Dec 2026:** a headless Edge/Playwright smoke against a
temporary local copy of the database passed: login page, editor sign-in,
dashboard, light/dark theme toggle, data-map graph render and the data-request
response comments editor loading and posting a comment, with no console, page
or CSP violations. The user/risk activity log pages remain covered by automated
HTTP tests; no browser interaction was performed on those two pages in this
pass.

Extensions marked required in `versions.yaml` must be present or the application
will fail in ways that look like application bugs. `php artisan opengrc:doctor`
checks this for you.

## Upgrade tiers

Upgrades are grouped by blast radius. Do not mix tiers in one change.

### Tier 1 — patch releases (safe to batch)

Composer/npm patch and minor updates inside an existing major. Routine.

- Update lockfiles, run the test suite, run `opengrc:doctor`, smoke test.
- No migration rewrite, no manual env changes.
- May be automated (see `renovate.json`), with CI as the gate.

### Tier 2 — build tooling

Node, npm, Vite, Tailwind, and the asset pipeline. These break builds, not data.

- Validate `npm ci && npm run build` on the supported Node LTS lines.
- Confirm `public/build/manifest.json` is regenerated and committed by deploy, not
  by hand.
- Roll back by reverting the lockfile and rebuilding; no database impact.

### Tier 3 — backend framework and libraries

Laravel, Filament, Livewire, Passport/Sanctum, nwidart modules.

- One major at a time, in its own branch and PR.
- Read the upstream upgrade guide and list every breaking change in the PR body.
- Require the full suite plus manual smoke test of every installed module.
- Filament major upgrades must also verify panels, widgets, and custom form
  components, because Filament deviations are not fully covered by tests.

### Tier 4 — runtime and data

PHP minor, database engine major, storage backend.

- Requires a restore-tested backup first. A backup you have not restored is a
  hope, not a backup.
- Run `php artisan migrate --pretend` and review the SQL before `migrate`.
- Verify queue workers are stopped during the switch and restarted after deploy.
- Keep the previous runtime installed until the smoke test passes.

## Compatibility gates

A change is only merged when:

- `composer validate --strict` passes.
- The PHPUnit suite passes on the supported PHP floor (8.4) and the next minor.
- `npm ci && npm run build` passes on the supported Node lines.
- `php artisan opengrc:doctor` reports no failures in a fresh clone.
- No new dependency is pre-release, abandoned, or unmaintained. Check the package
  page, not just the version number.

## Dependency rules

- **Commit both lockfiles.** `composer.lock` and `package-lock.json` are the real
  pins. `composer.json` ranges are intent; the lockfile is the build.
- **Deploy with `composer install --no-dev --prefer-dist`, never `composer update`.**
  Updating on deploy means production is a different build every time.
- **`npm ci`, never `npm install`**, in CI and deploys.
- **Prefer the current LTS of a dependency over the newest release.** A library
  that shipped last week has no upgrade history to learn from.
- **Freeze deliberately vulnerable or intentionally old packages only with a written
  exception** in `versions.yaml`. An undocumented old pin is indistinguishable from
  neglect.

## Known compatibility traps

These have all bitten OpenGRC or its sibling projects. They are cheap to check and
expensive to miss.

- **Windows paths in `.env`.** Dotenv treats backslashes inside double quotes as
  escape sequences, so `DB_DATABASE="C:\...\opengrc.sqlite"` fails to parse. Use
  forward slashes. The installer normalises this, and `opengrc:doctor` flags it.
- **NTS vs ZTS PHP builds.** Windows builds are commonly thread-safe (ZTS). Most
  extensions are fine, but SAPIs and some extension DLLs are build-specific. Match
  the build when installing extensions.
- **Missing extensions present silently at install, absent at runtime.** The CLI
  `php.ini` and the web SAPI `php.ini` can differ. Verify the web SAPI too.
- **Node engine drift.** Vite 8 refuses Node versions below 22.12 (Node 20 is
  end-of-life). A stale Node install fails at build time, not at install time.
- **Migration ordering on SQLite.** SQLite rebuilds tables for many ALTERs. Long
  migration chains are slower and less forgiving than on MySQL; test upgrades
  against a copy of a real SQLite file, not only a fresh database.
- **Cached config after env changes.** `config:cache` bakes `.env` values in. Any
  env change in production requires `php artisan optimize:clear` or a re-cache.
- **Passport keys are runtime state, not code.** Without `storage/oauth-*.key` the
  API guard throws "Invalid key supplied" at request time. The installer
  and the container entrypoint generate them; the test suite uses committed
  fixture keys because Linux permission checks reject bind-mounted key files.
- **`storage/app` holds the application key and evidence.** Persist it. Losing it
  while keeping the database makes encrypted values unreadable, and container
  restarts will appear to work until something encrypted is read.

## Review cadence

- **Monthly:** dependency dashboard review, patch/minor updates, security advisories.
- **Quarterly:** re-check upstream EOL dates, re-run the baseline table, confirm the
  Node and PHP lines are still supported, and update this document.
- **Yearly:** plan the runtime major (PHP) and framework major (Laravel/Filament).

Record the review date and any new exception in `versions.yaml` so the next person
inherits facts instead of folklore.

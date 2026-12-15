# OpenGRC health check — 2026-12-05

Local instance. Generated from `php artisan opengrc:doctor`, `php artisan test`,
and `git status`.

## State

- Branch HEAD: `c320496` — feat(evidence): raise a STIG finding at the worst failing check severity
- Release: `v0.1.0-alpha-21-52-gc320496`
- Working tree: clean, nothing modified, nothing committed by this check
- Laravel 13.43.0, PHP 8.4.27, SQLite

## What was changed

One pending migration was applied locally:

`2026_12_05_120000_add_user_foreign_key_to_socialite_users`

Pre-checks run before applying, because the migration deletes orphan rows:

| Check | Value |
|---|---|
| `socialite_users` rows | 0 |
| orphan rows (no matching `users.id`) | 0 |
| existing FK on `socialite_users.user_id` | none |

Nothing could be lost. Migration applied in ~160 ms. It now adds a cascading
foreign key from `socialite_users.user_id` to `users.id`.

No files were edited; the change is database state only.

## Doctor after the fix

21 pass, 0 fail, 2 warn.

- Migrations: 181 applied
- Migration integrity: 181 migrations match `database/migration-manifest.json`
  — manifest did not need regenerating
- Audit ledger: 51 entries, chain intact
- Evidence ledger: testing mode, immutability not enforced (expected locally)
- Queue backlog: 0, no failed jobs

## Remaining warnings

1. **URL source of truth** — `settings general.url` (`https://localhost`)
   overrides `APP_URL` (`http://127.0.0.1:8080`). Harmless locally; align both
   before a real deployment.
2. **Privileged MFA** — `admin@example.com` has no 2FA. Expected for the seeded
   dev admin; enrol before this instance is exposed anywhere.

## Test suite

`php artisan test` — **1285 passed, 2 skipped** (9316 assertions, 487.60 s).

## Not run in this check

Pint, PHPStan, `npm run build`, `opengrc:framework-audit`, and any browser or
design review. No front-end assets or framework data changed, so none was
warranted — but none of them was verified either.

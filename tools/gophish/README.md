# GoPhish operator tooling

Theme add-on: [`theme/README.md`](theme/README.md) documents the additive
`swocts-ops.js` / `swocts-ops.css` "Before you launch" panel (landing URL copy
buttons, preflight checklist and GRC links) for the SWOCTS GoPhish console.

## Operator ownership migration

`migrate_operator.py` prepares and applies the least-privilege migration from
the GoPhish `admin` account to a dedicated non-admin `awareness-operator`
(role `user`) that owns all awareness templates, pages, groups, SMTP profiles,
campaigns and results.

`campaign_preflight.py` is a read-only preflight for the next completed GoPhish
awareness campaign. Run it on `ocr-prod`:

```bash
python3 /home/rchaykoski/gophish/campaign-preflight-20270102.py
```

It checks the selected cohort size (>=10), template/page/SMTP existence,
credential capture flags (must be 0), external SMTP certificate strictness and
HTTP/HTTPS landing URL, without reading target rows or sending email. An
internal SMTP sink (`--smtp-id 1`) permits the internal LAN HTTP landing URL for
a lab-only test; external delivery (`--smtp-id 3`) still requires HTTPS. It
exits non-zero while blockers remain. A campaign also needs explicit
operator/BRC approval and consent for the cohort before launch; GoPhish
campaigns do not store that approval metadata. See
`docs/operations/gophish-scenario-planning.md` for the current KL-SIM
template/page IDs, preflight results and extra-domain checklist.

`check_domain.py <domain>` is a read-only DNS/TLS/landing check for a new
landing domain. It requires the GoPhish phish-server 404 signature for the bogus
`rid` (a generic Apache/WordPress 404 fails), and `--address` pins an IP for
split-horizon DNS testing while still checking TLS/SNI and Host:

```bash
python3 tools/gophish/check_domain.py new-domain.example
python3 tools/gophish/check_domain.py new-domain.example \
  --landing-url https://new-domain.example/landing/?rid=preflight
python3 tools/gophish/check_domain.py secure-vault.me \
  --address 173.236.198.118
```

## Safety

- Default mode is a read-only dry run.
- `--apply` requires the verified SQLite backup
  `/home/rchaykoski/gophish/data/gophish.db.bak-before-operator-migration-20270102`.
- The script creates the operator via the direct internal GoPhish API, stops
  GoPhish briefly, moves ownership in one SQLite transaction, restarts GoPhish,
  then verifies the operator can list campaigns.
- No password, API key or password hash is printed.

## Run

```bash
# on ocr-prod
python3 /home/rchaykoski/gophish/migrate-operator-20270102.py           # dry run
python3 /home/rchaykoski/gophish/migrate-operator-20270102.py --apply   # backup must exist
```

After applying, rotate the connector secrets (OpenBao `secret/opengrc/gophish-api`
and Reporting `.env` `GOPHISH_KEY`) to the operator API key, verify OpenGRC and
Reporting still see both campaigns, then keep the old admin key out of the
connectors. Rollback is restoring the backup while GoPhish is stopped and
reverting the OpenBao/Reporting `.env` backups.

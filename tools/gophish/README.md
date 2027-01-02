# GoPhish operator ownership migration

`migrate_operator.py` prepares and applies the least-privilege migration from
the GoPhish `admin` account to a dedicated non-admin `awareness-operator`
(role `user`) that owns all awareness templates, pages, groups, SMTP profiles,
campaigns and results.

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

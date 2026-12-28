# OpenMetadata deployment

OpenMetadata is deployed as a standalone catalog service on a dedicated VM on
`pve3`, separate from OpenGRC and OpenCyberRange. That keeps the catalog,
Elasticsearch and Airflow footprint, data and backups isolated from the GRC
console; OpenGRC reads it only through the read-only connector described in
[../integrations/openmetadata.md](../integrations/openmetadata.md) and ADR 0020.

## Placement

| Item | Value |
|---|---|
| Proxmox node | `pve3` (`172.16.16.98`) |
| VM | `1091`, name `OpenMetadata` |
| Resources | 8 vCPU, 24 GiB RAM, 100 GiB disk, `FasterContainers` |
| Address | `172.16.16.89/24`, gateway `172.16.16.16` |
| OS | Ubuntu 24.04 cloud image, Docker 29, Compose v5 |
| Version | OpenMetadata 2.1.2 (`docker.getcollate.io/openmetadata/server:2.1.2`) |
| Console/API | `https://172.16.16.89/` and `https://172.16.16.89/api` (certificate also covers `openmetadata.swocts.com`, which is not yet in DNS) |
| Access | UFW allows 22/80/443 only from `172.16.16.0/24` |

The service is internal-only. Ports `8585` (server), `8586` (admin/health),
`8080` (Airflow API), `5432` and `9200` are bound to `127.0.0.1` or only on the
Docker network; only Nginx on 80/443 is published. `opengrc-prod` reaches the
API at `https://172.16.16.89/api` with TLS verification against the private CA.

`FasterContainers` was 92% after allocating the VM disk, then dropped to
64.53% on 28 Dec 2026 after removing Nextcloud's stale unused 200 GiB disk and
moving PatchMon and NGXPM to `SlowContainers`. Monitor storage before adding
substantial catalog volume.

## Stack and hardening

The stack lives in `/opt/openmetadata/docker-compose.yml` and runs:

- `openmetadata-postgresql` (`openmetadata/postgresql:2.1.2`), initialised from
  `/opt/openmetadata/init/postgres-script.sql` with generated credentials for
  `openmetadata_db` and `airflow_db` (upstream image defaults are not used);
- Elasticsearch 9.3.0 with X-Pack security enabled and a generated password;
- the OpenMetadata server and migration job, plus the Airflow 3 ingestion
  service;
- Nginx on the VM terminating TLS with a private CA certificate at
  `/opt/openmetadata/certs/server.crt` (SANs include `172.16.16.89`,
  `127.0.0.1`, `openmetadata.swocts.com`, `openmetadata`, `localhost`).

Hardening applied on first boot:

- the default `admin` password for `admin@swocts.com` was rotated; the new
  password is in `/opt/openmetadata/secrets/admin-password.txt` (mode 600,
  root-only);
- self-signup is disabled, registration is restricted to `swocts.com`, and
  `admin@swocts.com` is the only basic-auth administrator;
- JWT signing uses a generated RSA key pair
  (`/opt/openmetadata/secrets/private_key.der` and `public_key.der`), not the
  image defaults;
- the database, Elasticsearch, Airflow and Fernet secrets are generated in
  `/opt/openmetadata/.env` (mode 600, root-only);
- session cookies are forced secure and HSTS is enabled at the application.

The admin password and bot token must not be posted in tickets or chat. Read
them from the VM when needed:

```bash
ssh openmetadata
sudo cat /opt/openmetadata/secrets/admin-password.txt
sudo cat /opt/openmetadata/secrets/opengrc-bot-token.txt
```

## OpenGRC source

OpenGRC has evidence source **7, `OpenMetadata (production)`**, with:

| Field | Value |
|---|---|
| API base URL | `https://172.16.16.89/api` |
| Bot | `OpenGRCReader` / `opengrcreader` (`opengrc-reader@swocts.com`) |
| Token | 90-day JWT, stored encrypted by OpenGRC and also at `/opt/openmetadata/secrets/opengrc-bot-token.txt` on the VM; expires around 2027-03-28 |
| CA bundle | `/var/www/html/storage/app/private/certs/openmetadata-ca.pem` inside the OpenGRC app container (persistent `opengrc_storage` volume) |
| Timeout | 20 seconds |

The catalog is currently empty, so collection writes one
`catalog-governance` record with status `unknown` and reason `no_tables`;
OpenGRC does not invent coverage from an empty catalog. Configure OpenMetadata
ingestion services/connectors (and ingestion credentials) before expecting
owned/classified catalog metrics to appear.

Run a collection from the OpenGRC host:

```bash
cd ~/opengrc
docker compose exec -T -e HOME=/tmp app php artisan opengrc:evidence:collect --source=7 --dry-run
docker compose exec -T -e HOME=/tmp app php artisan opengrc:evidence:collect --source=7
```

## Operations

```bash
ssh openmetadata
cd /opt/openmetadata
sudo docker compose ps
sudo docker compose logs --tail 100 openmetadata_server
sudo docker compose restart openmetadata-server
sudo nginx -t && sudo systemctl reload nginx
```

The VM boots on start (`onboot=1`), Docker is enabled, containers use
`restart: unless-stopped`, and Nginx is enabled. A reboot on 28 December 2026
was used to load the pending kernel update and verify the stack, TLS and the
OpenGRC source returned after boot.

### Backup

At minimum, dump the OpenMetadata database and preserve the private CA and
secrets:

```bash
cd /opt/openmetadata
sudo docker compose exec -T postgresql pg_dump -U postgres openmetadata_db | gzip > ~/openmetadata-db-$(date +%F).sql.gz
sudo docker compose exec -T postgresql pg_dump -U postgres airflow_db | gzip > ~/airflow-db-$(date +%F).sql.gz
sudo tar -czf ~/openmetadata-secrets-$(date +%F).tar.gz -C /opt/openmetadata certs secrets .env
```

Store backups encrypted/restricted. Proxmox snapshots/backups of VM 1091 cover
the Elasticsearch and volume state; restore a backup into a scratch stack before
relying on it.

### Rollback / removal

The service is not a dependency of OpenGRC; disabling source 7 stops catalog
evidence collection without affecting the console. To remove the deployment,
disable the source in OpenGRC, stop and back up VM 1091, then remove the VM and
its `FasterContainers` disk during a maintenance window.

## Remaining follow-ups

1. Move the console login to Authentik OIDC/SSO and remove or tightly control
   the basic-auth administrator; OpenMetadata cannot use Basic Auth and SSO at
   the same time, so test the break-glass basic path first.
2. Configure OpenMetadata ingestion connectors for the real data estate (and
   keep their credentials in a secrets manager/OpenBao rather than this VM).
3. Add `openmetadata.swocts.com` to internal DNS if the hostname is preferred
   over the IP; the certificate SAN already covers it.
4. Consider an NPM front door or private CA distribution for browser users;
   OpenGRC already trusts the private CA through the bundle above.
5. Add backup/monitoring jobs and watch `FasterContainers` capacity.

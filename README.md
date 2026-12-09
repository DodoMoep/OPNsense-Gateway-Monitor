# OPNsense Gateway Monitor

Central monitoring of gateways, gateway groups, default routes, failover and failback of many
OPNsense firewalls across customers and sites — with direct polling or local collectors that
keep recording while the connection to the central server is down.

* **Server** (`server/`): Laravel 13, MariaDB, Redis, Blade/Bootstrap UI, REST API, scheduler, workers.
* **Collector** (`collector/`): Go, SQLite buffer, outbound HTTPS push only.
* **Deployment** (`deploy/`): Docker Compose bundles for server and collector.
* **Notifications and reports**: per-customer SMTP servers and Microsoft 365 (Graph) tenants, HTTP webhooks,
  recipients and groups without user accounts, correlated incident messages (initial, update, escalation,
  all-clear), offline reviews, editable HTML/text templates (de/en), scheduled reports with PDF/CSV, delivery
  log with attempt history and honest delivery states ([docs/notifications.md](docs/notifications.md)).

```bash
cd deploy/server
cp .env.example .env            # set passwords, APP_URL
docker compose run --rm --no-deps app key   # paste the output into APP_KEY in .env
docker compose pull
docker compose up -d
docker compose exec app php artisan ogm:install --admin-email=admin@example.com
```

Documentation: see [`docs/`](docs/README.md) — installation, OPNsense API user with minimal
privileges, collector setup, offline operation, notifications, Microsoft Graph, reports, data model, API,
Zabbix, backup/restore, updates,
security, troubleshooting and known limitations.

Implementation progress and verification state: [`IMPLEMENTATION_STATUS.md`](IMPLEMENTATION_STATUS.md).

## Interpretation guide

| Term | Meaning |
|---|---|
| Gateway outage | dpinger alarm of one gateway (confirmed by log line or status reading) |
| Default route change | OPNsense set another default route (`ROUTING: setting inet default route …`) |
| Failover / failback | Route change with evidence that the previous gateway failed / return to the original gateway |
| Derived group failover | Active tier computed from gateway states and group trigger (never confirmed) |
| Traffic | Not observed — none of the above proves where traffic actually flowed |

License: MIT

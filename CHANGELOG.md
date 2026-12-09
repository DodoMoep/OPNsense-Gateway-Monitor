# Changelog

All notable changes to this project are documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and this project
adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [1.0.1] - 2026-12-09

### Added
- Dockhand deployment guide (`docs/dockhand.md`).
- Nginx Proxy Manager on a separate host documented in `docs/reverse-proxy.md`.

### Security
- Proxy headers are evaluated in the nginx container only, and only from addresses in
  `TRUSTED_PROXIES` (real-IP module). Previously Laravel trusted `X-Forwarded-*` from any client that
  reached the published port, because it only saw the nginx container as peer.
  **Upgrade note:** set `TRUSTED_PROXIES` to the reverse proxy address as seen by nginx (e.g. the LAN IP
  of a Nginx Proxy Manager host), no longer the Docker network.

### Fixed
- Server compose file: `.env` optional, secrets passed explicitly (works with Dockhand secret variables).
- Release assets use unique file names (server/collector compose and env examples collided).
- Installation guide downloads version-pinned files.

## [1.0.0] - 2026-12-09

### Added
- Central server (Laravel 13): customers, sites, firewalls, gateways, gateway groups, tenants, roles.
- OPNsense 26.7 adapter with capability matrix, error classification, TLS/CA options, SSRF protection.
- Direct monitoring with spread polling, backoff/jitter and historical log import.
- Event processor: gateway outages, default route changes, failover/failback episodes,
  derived group tiers, configuration warnings, data gaps.
- Go collector with SQLite offline buffer, registration, central configuration, at-least-once sync.
- Web UI (Bootstrap 5, DataTables 2, Chart.js, light/dark mode, German/English).
- Statistics with availability and data coverage, CSV export, notifications (SMTP, webhook),
  maintenance windows.
- REST API v1 with OpenAPI description, Zabbix template, health endpoints.
- Docker images (amd64/arm64), compose bundles, GitHub Actions CI/release, backup/restore scripts.

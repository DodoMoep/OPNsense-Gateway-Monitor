# Changelog

All notable changes to this project are documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and this project
adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [1.1.0] - 2026-12-11

### Added
- Notification and reporting system (ADR-0009):
  - Sending profiles (global and per customer) for SMTP (STARTTLS, implicit TLS, internal relays,
    own CA, certificate verification), Microsoft Graph (client secret or certificate, token cache,
    Retry-After handling) and HTTP webhooks, with default profiles, optional fallback profile and
    per-profile rate limit.
  - Recipients without user account, recipient groups, To/CC/BCC, language and time zone per recipient,
    de-duplication and strict tenant boundaries.
  - Rules for global, customer, site, firewall, gateway, gateway group and collector scope with
    correlation window, minimum duration, repetition, up to three escalation steps, all-clear message,
    time windows and maintenance windows; traceable resolution of global vs. specific rules.
  - Correlated incidents: initial message, status update, escalation and all-clear with outage times,
    replacement default routes, current default route and failback.
  - Offline review after synchronization instead of a flood of late messages (incomplete
    synchronization is marked).
  - New events: gateway monitoring disabled, firewall API authentication/permission errors, collector
    synchronization problems, buffer nearly full/full, low disk space, outdated version, configuration
    not applied, failed background jobs and scheduled tasks, notification delivery problems.
  - Restricted template language with built-in German/English templates, editor with sandboxed preview,
    versions, reset, duplicate, test send; customer and application logos, footer.
  - Scheduled reports (daily to yearly) with HTML body and optional PDF (Dompdf) and CSV attachments.
  - Delivery log with attempt history, statuses pending/queued/sending/accepted/failed/retry scheduled/
    delivery unknown/cancelled/suppressed, search, filters, resend and CSV export.
  - Permissions notifications.view/test/resend, notification-logs.view, mail-profiles.*, recipients.*,
    notification-templates.*, reports.*.
- Documentation: notifications, Microsoft Graph with Entra app registration and Exchange Online
  application RBAC, reports.

### Changed
- Notification channels were replaced by sending profiles; the update migrates existing channels,
  rules and deliveries (see docs/updates.md). The former e-mail channels use the new global default
  profile "Server mail settings (.env)".
- Worker processes the new "reports" queue after monitoring and notification jobs.
- Server image includes the PHP gd extension (images in PDF reports).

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

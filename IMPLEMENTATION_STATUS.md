# Implementation Status

This file is maintained continuously during development (brief section 37).

## Current phase

Phases 1–8 implemented and released (1.0.x). Addendum "notification and reporting system" (phase 9)
implemented; verification in CI see below.

## Environment constraints (important)

- The maintainer workstation used for the initial implementation had **no PHP, Composer, Go or
  Docker** available, and installing them was declined. Consequently:
  - PHP/Laravel tests, Pint, Larastan, Go tests, `go vet`, Docker builds and Compose validation
    are executed **only in GitHub Actions** (`.github/workflows/ci.yml`).
  - The JavaScript/Vite build was verified locally (Node 22).
  - `collector/go.sum` was resolved from `proxy.golang.org` / `sum.golang.org` with
    `scripts/go-resolve-sums.mjs`; CI verifies it with `go mod verify`.
  - `server/composer.lock` does not exist yet. CI and the Docker build resolve dependencies from
    `composer.json`; the CI job uploads the resolved `composer.lock` as an artifact. **Open task:**
    commit that lock file to make server builds reproducible.
- No real OPNsense firewall was reachable from the development environment. All OPNsense
  behaviour is based on the anonymized real API exports in `test-fixtures/opnsense/real-26.7/`
  plus clearly labelled synthetic fixtures.

## Plan / phases

| Phase | Scope | Status |
|---|---|---|
| 1 | Repository, Laravel skeleton, Bootstrap/Vite, Docker, MariaDB, Redis, Nginx, users, tenants, CI | implemented |
| 2 | OPNsense client, capability matrix, firewall management, status, routing, configuration, groups, connection test | implemented |
| 3 | Historic import, pagination, deduplication, sync state, event processor, outages, failover/failback | implemented |
| 4 | Go collector: registration, central configuration, SQLite buffer, offline operation, sync, heartbeat | implemented |
| 5 | UI: dashboards, firewall/gateway details, groups, failover, collectors, events | implemented |
| 6 | Statistics, aggregation, notifications, maintenance windows, CSV export | implemented |
| 7 | REST API v1, OpenAPI, Zabbix template, diagnostics, health endpoints | implemented |
| 8 | Security hardening, multi-arch images, GHCR release pipeline, backup/restore, docs | implemented |
| 9 | Addendum: sending profiles (SMTP, Microsoft Graph, webhook), recipients/groups, rules, correlation/incidents, escalation, offline review, templates, reports (PDF/CSV), delivery log, tests, docs | implemented (ADR-0009) |

"implemented" means code, tests and documentation exist in the repository. Whether the CI run is
green is tracked under *Verification* below.

## Verification

| Check | Where | Result |
|---|---|---|
| Fixture anonymization (no public IPs/hostnames/paths) | local | passed |
| Vite/JS build | local + CI | passed (CI run 48326617165) |
| PHPUnit (SQLite + MariaDB) | CI only | passed |
| Pint / Larastan (level 5) | CI only | passed (CI run 48415144745) |
| Go test / vet / govulncheck / go mod tidy | CI only | passed |
| Docker builds, compose config, e2e stack + backup/restore | CI only | passed |
| Multi-arch GHCR release incl. Trivy scan | CI only | passed (run 48328331544) |
| Real OPNsense integration | **not performed** | no device reachable |
| Real backup/restore on Docker host | **not performed** | scripted + CI smoke test only |
| Notification system (phase 9) unit/feature tests, Pint, Larastan level 5, Docker e2e | CI only | passed (CI run 48434597505) |
| Real SMTP server / Microsoft 365 (Graph) sending | **not performed** | no test accounts provided; covered by mocks (HTTP fake, array mailer) |
| HTML mail rendering in mail clients (Outlook, Gmail, Apple Mail) | **not performed** | manual check recommended |
| Update path 1.0.x → 1.1 with existing channels on MariaDB | CI migration run only | conversion logic reviewed, no fixture with legacy channel data |

## Decisions

See `docs/adr/`. Summary:

- ADR-0001 Monorepo with server, collector, nginx image and deployment bundles.
- ADR-0002 Unified ingestion envelope: direct mode and collector mode produce the same
  observation records; parsing and event processing happen centrally on the server.
- ADR-0003 Log fingerprinting with occurrence index and edge-second exclusion.
- ADR-0004 Log timestamps are local firewall time; 75-minute overlap window for DST safety.
- ADR-0005 Confidence model (confirmed / derived / assumed / unknown).
- ADR-0006 Pure-Go SQLite (modernc.org/sqlite) for CGO-free multi-arch collector builds.
- ADR-0007 Collector secrets: AES-256-GCM encrypted local store, key from Docker secret or
  generated key file.
- ADR-0008 Availability statistics: unknown time is excluded from availability and reported as
  coverage.
- ADR-0009 Notification and reporting system: transport profiles replace channels, incidents and
  correlation, rule resolution by specificity, restricted template engine, honest delivery states.

## Unverified assumptions

- OPNsense `searchPhrase` is a case-insensitive substring match on the log line (consistent with
  the fixtures, not confirmed by source review).
- `total_rows` = rows returned + 1 when more pages may exist (observed: 11/101/201/301/1001);
  the importer never relies on it as an exact count.
- `valid_from` is ignored by OPNsense 26.7 (fixture `*_time_candidate` returns the same rows as the
  unfiltered request) — filtering is done application-side.
- Gateway log timestamps are local firewall time without offset (confirmed by one `configctl`
  line carrying a Unix epoch: `09:37:20` local = `08:37:20Z`, i.e. CET).
- UUIDs in `ROUTING: killing states for unreachable gateway X [uuid]` do **not** match the
  configuration UUIDs (observed in fixtures) and are therefore not used for gateway identity.
- `/api/routing/settings/get` reports `defaultgw: "1"` for all gateways while
  `search_gateway` reports `defaultgw: true` only for WAN1; `search_gateway` is treated as
  authoritative for the default-candidate flag.
- Laravel 13 / Sanctum / Spatie Permission versions are constrained by ranges in
  `composer.json`; the exact resolved versions are only known after the first CI run.

## Open tasks

- Commit `server/composer.lock` (resolved in CI; artifact download requires authentication).
- Raise Larastan beyond level 5 (level 6 requires iterable value types on all array parameters/returns).
- Run the real-device integration checklist in `docs/testing.md` against an OPNsense 26.7 test
  firewall and record the results here.
- Release `v1.0.0` tagged 2026-12-09.
- Real integration test of SMTP and Microsoft Graph sending with provided test accounts
  (`docs/notifications-graph.md`), including Exchange application RBAC scope check.
- Optional: automated upgrade test 1.0.x → 1.1 with legacy notification channels in the e2e job.

## Known errors / CI findings fixed

| Finding (CI) | Fix |
|---|---|
| `composer.json` had broken JSON escapes (heredoc on Windows) | rewritten |
| Pint: fully qualified class names, import order | imports added/sorted (also config/, bootstrap/) |
| PHPUnit helper `status()` clashed with final PHPUnit method | renamed |
| Maintenance mode bound to Redis store (tests had no Redis) | default cache store |
| `events` table has no created_at/updated_at | `$timestamps = false` on Event |
| Statistics double-counted measurements at hour boundaries | half-open intervals |
| MariaDB: index name > 64 chars | explicit index name |
| go.mod not tidy; `go vet` lostcancel; gofmt | go.mod/go.sum from CI tidy output, fixes |
| govulncheck: stdlib vulnerabilities with Go 1.26.0 toolchain | CI uses current Go 1.27 |

| Larastan ≥ 2: datetime/array casts declared in `casts()` were not picked up (fields seen as string) | casts declared as `protected $casts` properties; relations carry generic return types |

Larastan runs at **level 5** (86 findings at first, fixed). Model casts are declared as
`protected $casts` properties because Larastan did not evaluate the `casts()` method in this
setup; `scripts/dev/generate-models.mjs` generates the same form.

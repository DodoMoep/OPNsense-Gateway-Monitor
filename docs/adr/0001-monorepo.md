# ADR-0001: Monorepo layout

Status: accepted

## Context
Server (Laravel), collector (Go), Nginx image, deployment bundles, Zabbix template and fixtures
must be versioned together because the collector ↔ server protocol and the shared fixtures are
contracts between components.

## Decision
One repository with `server/`, `collector/`, `docker/nginx/`, `deploy/server/`, `deploy/collector/`,
`integrations/zabbix/`, `test-fixtures/opnsense/`, `docs/`, `scripts/`. All images share one
SemVer version (Git tag `vX.Y.Z`). The Nginx image is built from the server's public assets of the
same commit so static asset hashes always match the application release.

## Consequences
A release always ships server, nginx and collector images with the same version. Compatibility is
expressed by the collector protocol version (`protocol_version` in register/heartbeat), not by
image versions; the server accepts protocol versions listed in `config/ogm.php`.

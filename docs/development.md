# Entwicklung

## Struktur

```
server/      Laravel 13 (app, config, database, resources, routes, tests)
collector/   Go (cmd, internal/{agent,config,logs,opnsense,secrets,server,store}, migrations, tests)
docker/nginx Nginx-Image
deploy/      Compose-Bundles Server und Collector
integrations/zabbix, test-fixtures/opnsense, docs, scripts, .github/workflows
```

## Lokal mit Docker (ohne lokale Toolchains)

```bash
# Server-Tests
docker run --rm -v "$PWD":/w -w /w/server composer:2 sh -c "composer install && php artisan test"
# Collector-Tests
docker run --rm -v "$PWD":/w -w /w/collector golang:1.27 go test ./...
# Frontend
docker run --rm -v "$PWD":/w -w /w/server node:26-alpine sh -c "npm ci && npm run build"
```
Mit lokalem PHP 8.4/Go 1.26+/Node 22+ entsprechend direkt.

## Konventionen

* Code, Bezeichner, API-Felder, Commit-Messages: Englisch; UI: Deutsch (Standard) und Englisch über
  `lang/de.json` (Schlüssel = englischer Text) und Gruppen-Dateien (`scripts/dev/translations.mjs`).
* Conventional Commits (`feat:`, `fix:`, `docs:`, …), keine Co-Autoren-Trailer.
* PHP: Pint (laravel preset), Larastan; Go: gofmt, go vet, staticcheck.
* Neue Logformate: Parser in `App\Ingestion\Parsing` **und** Test mit echter/synthetischer Fixture.
* Änderungen am Paging- oder Fingerprint-Algorithmus immer in PHP (`LogPager`, `Fingerprint`) **und** Go
  (`internal/logs`) – gemeinsamer Testvektor `test-fixtures/opnsense/synthetic/fingerprint-vectors.json`.

## CI

`.github/workflows/ci.yml` meldet Pint-/gofmt-Abweichungen, Larastan- und Testfehler zusätzlich als
Annotations (`scripts/ci/annotate.py`). Releases: Tag `vX.Y.Z` → Multi-Arch-Images in GHCR, SBOM,
Provenance, GitHub Release mit Abschnitt aus `CHANGELOG.md`.

## Hilfsskripte

| Skript | Zweck |
|---|---|
| `scripts/anonymize-fixtures.mjs` | reale API-Exporte anonymisieren, bevor sie committet werden |
| `scripts/go-resolve-sums.mjs` | Go-Modulgraph ohne lokale Go-Toolchain auflösen |
| `scripts/dev/zabbix-template.mjs` | Zabbix-Template erzeugen |
| `scripts/dev/translations.mjs`, `extract-translations.mjs` | Übersetzungen erzeugen/prüfen |
| `scripts/dev/php-lint-imports.mjs`, `php-import-fqcn.mjs` | Import-Prüfungen ohne PHP-Toolchain |

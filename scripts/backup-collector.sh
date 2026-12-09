#!/usr/bin/env bash
# Consistent collector backup (SQLite online backup via VACUUM INTO, safe while running with WAL).
# Run in deploy/collector next to compose.yaml.
set -euo pipefail
COMPOSE=${COMPOSE:-docker compose}
TARGET=${1:-./backups}
mkdir -p "$TARGET"
name="collector-$(date -u +%Y%m%dT%H%M%SZ).db"
$COMPOSE exec -T collector /usr/local/bin/ogm-collector backup "/data/backups/$name"
project=$($COMPOSE config --format json | python3 -c 'import json,sys; print(json.load(sys.stdin)["name"])' 2>/dev/null || echo ogm-collector)
docker run --rm -v "${project}_collector_data:/data:ro" -v "$(cd "$TARGET" && pwd):/backup" alpine:3 sh -c "cp /data/backups/$name /backup/ && cp -r /data/keys /backup/keys-$name 2>/dev/null || true"
$COMPOSE exec -T collector /usr/local/bin/ogm-collector backup --prune "/data/backups" >/dev/null || true
echo "backup written to $TARGET/$name (plus data key directory if present – store securely)"

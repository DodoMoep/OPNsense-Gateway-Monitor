#!/usr/bin/env bash
# Consistent backup of the central server (run in deploy/server next to compose.yaml).
#   scripts/backup-server.sh [target-dir]
# Contents: MariaDB dump (single transaction), app storage volume, Redis data (queue), .env (APP_KEY!).
set -euo pipefail
COMPOSE=${COMPOSE:-docker compose}
TARGET=${1:-./backups/$(date -u +%Y%m%dT%H%M%SZ)}
mkdir -p "$TARGET"
chmod 700 "$TARGET"
set -a; . ./.env; set +a
project=$($COMPOSE config --format json | python3 -c 'import json,sys; print(json.load(sys.stdin)["name"])' 2>/dev/null || echo ogm)

echo "[backup] database"
$COMPOSE exec -T -e MYSQL_PWD="$DB_ROOT_PASSWORD" mariadb \
  mariadb-dump --single-transaction --quick --routines --triggers --events -uroot "${DB_DATABASE:-ogm}" | gzip -9 > "$TARGET/database.sql.gz"

echo "[backup] redis (BGSAVE + AOF files)"
$COMPOSE exec -T -e REDISCLI_AUTH="$REDIS_PASSWORD" redis redis-cli BGSAVE >/dev/null || true
sleep 2
docker run --rm -v "${project}_redis_data:/data:ro" -v "$(cd "$TARGET" && pwd):/backup" alpine:3 tar czf /backup/redis.tgz -C /data .

echo "[backup] app storage"
docker run --rm -v "${project}_app_storage:/data:ro" -v "$(cd "$TARGET" && pwd):/backup" alpine:3 tar czf /backup/storage.tgz -C /data .

echo "[backup] configuration (.env contains APP_KEY – store securely)"
cp .env "$TARGET/env"
chmod 600 "$TARGET/env"
( cd "$TARGET" && sha256sum database.sql.gz redis.tgz storage.tgz env > SHA256SUMS )
echo "[backup] done: $TARGET"

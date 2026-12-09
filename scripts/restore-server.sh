#!/usr/bin/env bash
# Restore a backup created by backup-server.sh (run in deploy/server).
#   scripts/restore-server.sh <backup-dir>
# WARNING: replaces the current database, storage and Redis data.
set -euo pipefail
COMPOSE=${COMPOSE:-docker compose}
SRC=${1:?backup directory required}
( cd "$SRC" && sha256sum -c SHA256SUMS )
[ -f .env ] || cp "$SRC/env" .env
set -a; . ./.env; set +a
project=$($COMPOSE config --format json | python3 -c 'import json,sys; print(json.load(sys.stdin)["name"])' 2>/dev/null || echo ogm)
SRC_ABS=$(cd "$SRC" && pwd)

echo "[restore] stopping application containers"
$COMPOSE stop app worker scheduler nginx || true

echo "[restore] volumes"
for vol in app_storage redis_data; do
  docker volume create --label "com.docker.compose.project=${project}" --label "com.docker.compose.volume=${vol}" "${project}_${vol}" >/dev/null
done
$COMPOSE stop redis || true
docker run --rm -v "${project}_app_storage:/data" -v "$SRC_ABS:/backup:ro" alpine:3 sh -c 'rm -rf /data/* && tar xzf /backup/storage.tgz -C /data && chown -R 82:82 /data'
docker run --rm -v "${project}_redis_data:/data" -v "$SRC_ABS:/backup:ro" alpine:3 sh -c 'rm -rf /data/* && tar xzf /backup/redis.tgz -C /data'

echo "[restore] database"
$COMPOSE up -d mariadb redis
for i in $(seq 1 60); do
  $COMPOSE exec -T mariadb healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1 && break
  sleep 2
done
$COMPOSE exec -T -e MYSQL_PWD="$DB_ROOT_PASSWORD" mariadb mariadb -uroot -e "DROP DATABASE IF EXISTS \`${DB_DATABASE:-ogm}\`; CREATE DATABASE \`${DB_DATABASE:-ogm}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; GRANT ALL ON \`${DB_DATABASE:-ogm}\`.* TO '${DB_USERNAME:-ogm}'@'%';"
gunzip -c "$SRC/database.sql.gz" | $COMPOSE exec -T -e MYSQL_PWD="$DB_ROOT_PASSWORD" mariadb mariadb -uroot "${DB_DATABASE:-ogm}"

echo "[restore] starting stack (pending migrations run automatically)"
$COMPOSE up -d
echo "[restore] done"

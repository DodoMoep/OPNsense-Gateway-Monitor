#!/usr/bin/env bash
# CI end-to-end test of the production compose stack with locally built images:
# start -> install admin -> create data -> backup -> destroy everything -> restore -> verify.
set -euo pipefail
trap 'rc=$?; if [ $rc -ne 0 ]; then echo "=== e2e failed (exit $rc) at line $LINENO"; docker compose ps -a; docker compose logs --tail=80 app worker scheduler nginx mariadb redis; fi' EXIT
set -x
cd "$(dirname "$0")/../../deploy/server"
export OGM_VERSION=ci
export COMPOSE="docker compose"
cp .env.example .env
sed -i "s/^DB_PASSWORD=.*/DB_PASSWORD=ci-db-pass/; s/^DB_ROOT_PASSWORD=.*/DB_ROOT_PASSWORD=ci-root-pass/; s/^REDIS_PASSWORD=.*/REDIS_PASSWORD=ci-redis-pass/; s#^APP_URL=.*#APP_URL=http://localhost:8080#; s/^SESSION_SECURE_COOKIE=.*/SESSION_SECURE_COOKIE=false/; s/^MAIL_MAILER=.*/MAIL_MAILER=log/; s/^OGM_VERSION=.*/OGM_VERSION=ci/" .env
key=$(docker compose run --rm --no-deps -e APP_KEY= app key | tail -n1)
sed -i "s#^APP_KEY=.*#APP_KEY=${key}#" .env

wait_healthy() {
  for i in $(seq 1 90); do
    if curl -fsS http://localhost:8080/health/ready >/dev/null 2>&1; then return 0; fi
    sleep 2
  done
  docker compose ps; docker compose logs --tail=200 app; return 1
}

docker compose up -d
wait_healthy
docker compose exec -T app php artisan ogm:install --admin-email=admin@example.com --admin-password='Ci-Admin-Pass-123'
login_page=$(curl -fsS http://localhost:8080/login)
grep -q 'name="_token"' <<<"$login_page"
health=$(curl -fsS http://localhost:8080/api/v1/health)
grep -q '"ok"' <<<"$health"
asset=$(grep -o "/build/assets/app-[^\"]*[.]css" <<<"$login_page" | head -n1 || true)
test -n "$asset" && curl -fsS -o /dev/null "http://localhost:8080${asset}"
# Spoofed proxy headers from an untrusted source must not change scheme or host.
spoofed=$(curl -fsS -H 'X-Forwarded-Proto: https' -H 'X-Forwarded-Host: evil.example' -H 'X-Forwarded-For: 203.0.113.9' http://localhost:8080/login)
if grep -qE 'evil[.]example|https://localhost' <<<"$spoofed"; then echo "spoofed X-Forwarded-* headers were trusted" >&2; exit 1; fi
grep -q 'http://localhost:8080/build/' <<<"$spoofed"
docker compose exec -T app php artisan tinker --execute='App\Models\Customer::create(["name"=>"E2E","customer_number"=>"E2E-1","status"=>"active","timezone"=>"Europe/Berlin"]);'

../../scripts/backup-server.sh ./backups/e2e
docker compose down -v
../../scripts/restore-server.sh ./backups/e2e
wait_healthy
test "$(docker compose exec -T app php artisan tinker --execute='echo App\Models\Customer::where("customer_number","E2E-1")->count();' | tail -n1)" = "1"
test "$(docker compose exec -T app php artisan tinker --execute='echo App\Models\User::count();' | tail -n1)" = "1"
echo "e2e ok"
docker compose down -v

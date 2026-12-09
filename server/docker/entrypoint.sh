#!/bin/sh
# Entrypoint for app / worker / scheduler / migrate containers.
set -eu

# Docker secrets: VAR_FILE=/run/secrets/x -> VAR
for var in APP_KEY DB_PASSWORD REDIS_PASSWORD MAIL_PASSWORD OGM_ADMIN_PASSWORD; do
    file_var="${var}_FILE"
    eval "file=\${$file_var:-}"
    if [ -n "$file" ]; then
        if [ ! -r "$file" ]; then echo "{\"level\":\"error\",\"message\":\"cannot read $file_var\"}" >&2; exit 1; fi
        export "$var"="$(cat "$file")"
    fi
done
export FPM_MAX_CHILDREN="${FPM_MAX_CHILDREN:-16}"

if [ -z "${APP_KEY:-}" ]; then
    echo '{"level":"error","message":"APP_KEY is not set. Generate one with: docker compose run --rm app key"}' >&2
    [ "${1:-app}" = "key" ] || exit 1
fi

cache_config() {
    php artisan config:cache >/dev/null
    php artisan route:cache >/dev/null
    php artisan view:cache >/dev/null
    php artisan event:cache >/dev/null
}

case "${1:-app}" in
    app)
        cache_config
        if [ "${AUTO_MIGRATE:-true}" = "true" ]; then
            # --isolated uses an atomic cache lock: never two migrations in parallel.
            php artisan migrate --force --isolated --no-interaction
            php artisan db:seed --class='Database\Seeders\RolesAndPermissionsSeeder' --force --no-interaction >/dev/null
        fi
        exec php-fpm --nodaemonize
        ;;
    worker)
        cache_config
        exec php artisan queue:work --queue=polling,notifications,default,reports --sleep=1 --tries=3 --max-time=3600 --timeout=900 --no-interaction
        ;;
    scheduler)
        cache_config
        exec php artisan schedule:work --no-interaction
        ;;
    migrate)
        cache_config
        exec php artisan migrate --force --isolated --no-interaction
        ;;
    key)
        exec php artisan key:generate --show --no-interaction
        ;;
    *)
        exec "$@"
        ;;
esac

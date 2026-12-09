# syntax=docker/dockerfile:1.7
# OPNsense Gateway Monitor – server image (app / worker / scheduler share this image).
ARG PHP_VERSION=8.4

# ---------------------------------------------------------------- composer dependencies
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock* ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative --no-scripts

# ---------------------------------------------------------------- frontend assets
FROM node:26-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY vite.config.js ./
COPY resources ./resources
RUN npm run build

# ---------------------------------------------------------------- runtime
FROM php:${PHP_VERSION}-fpm-alpine AS runtime
ARG APP_VERSION=dev
ARG VCS_REF=unknown
ARG BUILD_DATE=unknown
LABEL org.opencontainers.image.title="opnsense-gateway-monitor-server" \
      org.opencontainers.image.description="OPNsense Gateway Monitor – central server (Laravel)" \
      org.opencontainers.image.source="https://github.com/DodoMoep/OPNsense-Gateway-Monitor" \
      org.opencontainers.image.licenses="MIT" \
      org.opencontainers.image.version="${APP_VERSION}" \
      org.opencontainers.image.revision="${VCS_REF}" \
      org.opencontainers.image.created="${BUILD_DATE}"

COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_mysql intl pcntl bcmath opcache redis zip gd \
    && rm /usr/local/bin/install-php-extensions \
    && apk add --no-cache tini tzdata \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/php.ini $PHP_INI_DIR/conf.d/zz-ogm.ini
COPY docker/fpm-pool.conf /usr/local/etc/php-fpm.d/zz-ogm.conf
COPY docker/entrypoint.sh /usr/local/bin/ogm-entrypoint

WORKDIR /var/www/html
COPY --chown=www-data:www-data . .
COPY --chown=www-data:www-data --from=vendor /app/vendor ./vendor
COPY --chown=www-data:www-data --from=assets /app/public/build ./public/build

RUN chmod 0755 /usr/local/bin/ogm-entrypoint \
    && rm -rf tests docker node_modules .env \
    && mkdir -p storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache

ENV APP_VERSION=${APP_VERSION} \
    APP_ENV=production \
    LOG_CHANNEL=stderr_json \
    PHP_OPCACHE_VALIDATE_TIMESTAMPS=0

USER www-data
RUN php artisan package:discover --ansi
EXPOSE 9000
VOLUME ["/var/www/html/storage"]
HEALTHCHECK --interval=30s --timeout=10s --start-period=60s --retries=3 CMD ["php", "artisan", "ogm:health"]
ENTRYPOINT ["/sbin/tini", "--", "/usr/local/bin/ogm-entrypoint"]
CMD ["app"]

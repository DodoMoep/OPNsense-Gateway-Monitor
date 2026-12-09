# syntax=docker/dockerfile:1.7
# Nginx front for the server image. Static assets are built from the same sources and
# lockfile as the server image of the same release (Vite output is deterministic).
# Build context: repository root.

FROM node:26-alpine AS assets
WORKDIR /app
COPY server/package.json server/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY server/vite.config.js ./
COPY server/resources ./resources
RUN npm run build

FROM nginxinc/nginx-unprivileged:1.31-alpine
ARG APP_VERSION=dev
ARG VCS_REF=unknown
LABEL org.opencontainers.image.title="opnsense-gateway-monitor-nginx" \
      org.opencontainers.image.description="OPNsense Gateway Monitor – nginx front" \
      org.opencontainers.image.source="https://github.com/DodoMoep/OPNsense-Gateway-Monitor" \
      org.opencontainers.image.licenses="MIT" \
      org.opencontainers.image.version="${APP_VERSION}" \
      org.opencontainers.image.revision="${VCS_REF}"
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --chmod=0755 docker/nginx/40-ogm-real-ip.sh /docker-entrypoint.d/40-ogm-real-ip.sh
COPY server/public/robots.txt /var/www/html/public/robots.txt
COPY --from=assets /app/public/build /var/www/html/public/build
EXPOSE 8080
HEALTHCHECK --interval=30s --timeout=5s --retries=3 CMD wget -q -O /dev/null http://127.0.0.1:8080/nginx-health || exit 1

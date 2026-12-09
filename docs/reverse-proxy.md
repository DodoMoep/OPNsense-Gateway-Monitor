# Externer Reverse Proxy

Der Stack veröffentlicht nur `nginx` auf `HTTP_PORT` (Standard 8080, unverschlüsselt). TLS terminiert ein
vorgelagerter Proxy. `TRUSTED_PROXIES` muss die Adressen enthalten, von denen `X-Forwarded-*`-Header
akzeptiert werden (Compose-Netz + Proxy), sonst erkennt Laravel weder HTTPS noch Client-IP (wichtig für
sichere Cookies und Login-Rate-Limits). Niemals `*` verwenden.

## Nginx

```nginx
server {
    listen 443 ssl http2;
    server_name monitor.example.com;
    ssl_certificate     /etc/ssl/monitor.crt;
    ssl_certificate_key /etc/ssl/monitor.key;
    client_max_body_size 40m;          # Collector-Batches
    location / {
        proxy_pass http://10.0.0.20:8080;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header X-Forwarded-Host $host;
        proxy_set_header X-Forwarded-Port 443;
        proxy_read_timeout 300s;
    }
}
```

## HAProxy

```
frontend https
    bind :443 ssl crt /etc/haproxy/certs/monitor.pem alpn h2,http/1.1
    http-request set-header X-Forwarded-Proto https
    http-request set-header X-Forwarded-Port 443
    option forwardfor
    default_backend ogm
backend ogm
    server ogm1 10.0.0.20:8080 check
    timeout server 300s
```

## Gemeinsames Docker-Netz statt Port

```bash
docker compose -f compose.yaml -f compose.proxy.yaml up -d   # PROXY_NETWORK=proxy (extern)
```
Der Port wird dann nicht veröffentlicht; der Proxy erreicht `nginx:8080` im Netz `proxy`.
Die Standardinstallation setzt kein externes Netz voraus.

## Collector

Collector verbinden sich ausschließlich ausgehend per HTTPS zu `APP_URL`. Der Pfad `/api/v1/collector/*`
muss erreichbar sein; Request-Bodies bis 40 MB (gzip-komprimierte Batches).

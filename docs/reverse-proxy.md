# Externer Reverse Proxy

Der Stack veröffentlicht nur `nginx` auf `HTTP_PORT` (Standard 8080, unverschlüsselt). TLS terminiert ein
vorgelagerter Proxy.

## TRUSTED_PROXIES

`TRUSTED_PROXIES` enthält die Adresse(n) des Reverse Proxys, **so wie der `nginx`-Container sie sieht**
(kommagetrennte IPs/CIDRs). Nur Anfragen von diesen Adressen dürfen per `X-Forwarded-For` die Client-IP
und per `X-Forwarded-Proto: https` HTTPS setzen. Ohne passenden Eintrag erkennt die Anwendung weder
HTTPS (sichere Cookies, Weiterleitungen) noch die echte Client-IP (Login-Rate-Limits, Audit-Log).

| Aufbau | Wert |
|---|---|
| Proxy auf anderem Host, z. B. Nginx Proxy Manager (Port 8080 veröffentlicht) | LAN-IP des Proxy-Hosts, z. B. `192.168.10.5` |
| Proxy-Container im gemeinsamen Docker-Netz (`compose.proxy.yaml`) | Subnetz dieses Netzes (`docker network inspect proxy`) |
| ohne Proxy (nur Test) | leer |

Ausgewertet wird das ausschließlich im `nginx`-Container. PHP erhält die aufgelöste Client-IP und
`HTTPS=on`; alle `X-Forwarded-*`-Header werden vorher entfernt. Gefälschte Header von anderen Absendern
bleiben dadurch wirkungslos. `*` wird abgelehnt.

**Welche Adresse kommt an?** Nach dem ersten Aufruf über den Proxy im Log des `nginx`-Containers
nachsehen. Die erste Spalte jeder Zugriffszeile ist die Absenderadresse, solange sie noch nicht als
vertrauenswürdig eingetragen ist. Erreicht der Proxy den Host über IPv6 und ist für Docker kein
`ip6tables` aktiv, erscheint stattdessen die Gateway-Adresse des Docker-Netzes (z. B. `172.18.0.1`).
Diese dann eintragen und den Port mit `HTTP_BIND` auf die IPv4-Adresse des Hosts beschränken.

## Nginx Proxy Manager auf einem anderen Host

Der Stack bleibt unverändert: `nginx` veröffentlicht Port 8080 auf dem Host der Zentrale.

1. In `.env` bzw. den Stack-Variablen der Zentrale:
   ```
   TRUSTED_PROXIES=192.168.10.5      # LAN-IP des NPM-Hosts
   HTTP_BIND=192.168.10.20           # optional: nur auf der LAN-IP des Zentral-Hosts lauschen
   APP_URL=https://monitor.example.com
   SESSION_SECURE_COOKIE=true
   ```
   Danach den Stack neu deployen (`docker compose up -d`), damit `nginx` die Einstellung übernimmt.
2. Im NPM *Hosts → Proxy Hosts → Add Proxy Host*:
   * *Details*: Domain `monitor.example.com`, Scheme `http`, Forward Hostname/IP `192.168.10.20`
     (Host der Zentrale), Forward Port `8080`. *Websockets Support* ist nicht nötig.
     *Block Common Exploits* kann aktiviert werden.
   * *SSL*: Zertifikat wählen oder anfordern, *Force SSL* und *HTTP/2 Support* aktivieren, *HSTS* nach
     erfolgreichem Test.
   * *Advanced* → Custom Nginx Configuration:
     ```nginx
     client_max_body_size 40m;    # Collector-Batches
     proxy_read_timeout 300s;     # lange Exporte/Importe
     ```
   NPM setzt `X-Forwarded-For` und `X-Forwarded-Proto` selbst; weitere Header sind nicht nötig.
3. Prüfen: `https://monitor.example.com` aufrufen und anmelden. Im Audit-Log
   (Menüpunkt *Audit-Log*, Eintrag `auth.login`) muss die echte Client-IP stehen, nicht die des NPM-Hosts.

Port 8080 ist unverschlüsselt und sollte nur vom Proxy erreichbar sein. Gefälschte Header sind von
anderen Absendern zwar wirkungslos, die Anmeldung würde dort aber ohne TLS übertragen. Docker umgeht
`ufw`/`firewalld`; eine Einschränkung gehört in die Kette `DOCKER-USER`, z. B.:

```bash
iptables -I DOCKER-USER -p tcp -m conntrack --ctorigdstport 8080 --ctdir ORIGINAL ! -s 192.168.10.5 -j DROP
```

(Regel mit den Mitteln der Distribution dauerhaft speichern.)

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

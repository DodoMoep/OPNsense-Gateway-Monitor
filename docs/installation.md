# Installation (Zentrale)

## Voraussetzungen

* Linux-Host (amd64 oder arm64) mit Docker Engine ≥ 24 und Docker Compose v2.24+
* Keine native Installation von PHP, Composer, Node, Go, MariaDB oder Redis nötig
* 2 vCPU, 4 GB RAM für ~50 Firewalls (Richtwert), SSD-Speicher
* DNS-Name und TLS-Zertifikat am vorgelagerten Reverse Proxy ([reverse-proxy.md](reverse-proxy.md))
* Ausgehende Verbindungen zu den OPNsense-APIs (Direct Monitoring), SMTP und Webhook-Zielen

## Schritte

```bash
mkdir -p /opt/ogm && cd /opt/ogm
VERSION=1.0.1   # gewünschte Version
BASE=https://raw.githubusercontent.com/DodoMoep/OPNsense-Gateway-Monitor/v$VERSION/deploy/server
curl -fLO "$BASE/compose.yaml"
curl -fLO "$BASE/compose.proxy.yaml"   # nur bei externem Proxy-Netz
curl -fL -o .env "$BASE/.env.example"
# alternativ: Repository klonen und deploy/server verwenden
```

1. `.env` bearbeiten:
   * `OGM_VERSION` auf eine feste Version setzen (z. B. `1.0.1`) – `latest` nur für Tests
   * `APP_URL` (öffentliche URL), `DB_PASSWORD`, `DB_ROOT_PASSWORD`, `REDIS_PASSWORD` (lange Zufallswerte, z. B. `openssl rand -base64 32`)
   * `TRUSTED_PROXIES`: Adresse des Reverse Proxys, wie der `nginx`-Container sie sieht (z. B. LAN-IP des
     Proxy-Hosts), siehe [reverse-proxy.md](reverse-proxy.md#trusted_proxies)
   * SMTP-Werte für Benachrichtigungen und Passwort-Reset
2. Application Key erzeugen und in `.env` als `APP_KEY` eintragen (**sicher aufbewahren** – ohne ihn sind API-Zugangsdaten nicht entschlüsselbar):
   ```bash
   docker compose run --rm --no-deps app key
   ```
   Alternativ als Docker Secret: `APP_KEY_FILE=/run/secrets/app_key`.
3. Start:
   ```bash
   docker compose pull
   docker compose up -d
   docker compose ps          # alle Dienste "healthy"
   ```
   Der `app`-Container führt beim Start die Migrationen mit `--isolated` aus (atomare Sperre, nie parallel) und legt Rollen/Rechte an.
4. Ersten Super-Administrator anlegen:
   ```bash
   docker compose exec app php artisan ogm:install --admin-email=admin@example.com
   ```
   Ohne `--admin-password` wird ein Passwort generiert und **einmalig** ausgegeben.
5. Anmelden unter `APP_URL`, Zwei-Faktor-Authentifizierung im Profil aktivieren.

## Dienste und Volumes

| Dienst | Image | Persistenz |
|---|---|---|
| app, worker, scheduler | `opnsense-gateway-monitor-server` | `app_storage` (CA-Dateien, private Ablage) |
| nginx | `opnsense-gateway-monitor-nginx` | – (read-only) |
| mariadb | `mariadb:11.8` | `mariadb_data` |
| redis | `redis:8-alpine` (AOF) | `redis_data` (Queue überdauert Neustarts) |

MariaDB und Redis hängen nur am internen Netz `backend` (ohne Internet, keine veröffentlichten Ports).
Logs gehen strukturiert (JSON) nach stdout/stderr, Rotation über den Docker-Log-Treiber (`max-size 20m`, `max-file 5`).

## Skalierung

* Mehr Firewalls: `OGM_WORKER_REPLICAS` erhöhen (Polls sind je Firewall/Datentyp eindeutig gesperrt).
* Der Scheduler darf nur einmal laufen (Tasks zusätzlich mit `onOneServer`).

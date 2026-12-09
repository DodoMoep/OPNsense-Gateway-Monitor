# Deployment mit Dockhand

Diese Anleitung beschreibt, wie Zentrale und Collector als Compose-Stacks über
[Dockhand](https://dockhand.pro) bereitgestellt werden. Grundlagen wie Hardware, Reverse Proxy und
Sicherheit stehen in [installation.md](installation.md), [reverse-proxy.md](reverse-proxy.md) und
[security.md](security.md). Hier geht es nur um die Bedienung in Dockhand.

> Bezeichnungen der Dockhand-Oberfläche stammen aus dem [Dockhand-Handbuch](https://dockhand.pro/manual)
> und können sich zwischen Dockhand-Versionen ändern.

## Überblick

| Stack | Dockhand-Umgebung | Dienste | Anzahl |
|---|---|---|---|
| `ogm` (Zentrale) | Host der Zentrale | `app`, `worker`, `scheduler`, `nginx`, `mariadb`, `redis` | 1 |
| `ogm-collector-<standort>` | Docker-Host am Standort | `collector` | 1 je Standort mit Collector |

* Die Zentrale ist **ein** Stack. Die sechs Container gehören zusammen und dürfen nicht einzeln als
  Container angelegt werden, sonst fehlen Netze, Healthchecks und Startreihenfolge.
* Firewalls im Modus *Direct Monitoring* brauchen keinen eigenen Container. Sie werden von der Zentrale
  abgefragt.
* Collector-Hosts liegen meist hinter NAT. In Dockhand eignet sich dafür eine Umgebung vom Typ
  **Hawser Edge**: Der Agent baut nur ausgehende Verbindungen auf, wie der Collector selbst.

## Voraussetzungen

* Dockhand ist installiert, die Anmeldung unter *Settings → Authentication* ist aktiviert.
* Unter *Settings → Environments* sind eingerichtet:
  * der Host der Zentrale (*Local socket*, *Direct TCP* oder *Hawser Standard*),
  * je Standort der Collector-Host (empfohlen *Hawser Edge*).
* Docker Compose **v2.24 oder neuer** auf den Zielhosts. Das Compose-File nutzt `env_file` mit
  `required: false` und `!reset`.
* Die Images liegen öffentlich auf `ghcr.io/dodomoep`. Ein Registry-Login ist nicht nötig.

## 1. Zentrale

### 1.1 Geheimnisse vorbereiten

Diese Werte einmal erzeugen und **zusätzlich außerhalb von Dockhand** sicher ablegen, z. B. im
Passwort-Manager. Ohne `APP_KEY` lassen sich gespeicherte OPNsense-Zugangsdaten nach einem Restore nicht
mehr entschlüsseln.

```bash
echo "APP_KEY=base64:$(openssl rand -base64 32)"
echo "DB_PASSWORD=$(openssl rand -base64 32 | tr -d '/+=')"
echo "DB_ROOT_PASSWORD=$(openssl rand -base64 32 | tr -d '/+=')"
echo "REDIS_PASSWORD=$(openssl rand -base64 32 | tr -d '/+=')"
```

Unter Windows (PowerShell):

```powershell
"APP_KEY=base64:" + [Convert]::ToBase64String([Security.Cryptography.RandomNumberGenerator]::GetBytes(32))
```

`APP_KEY` muss mit `base64:` beginnen und 32 Byte Schlüsselmaterial enthalten. Der Befehl
`docker compose run --rm app key` aus der CLI-Anleitung erzeugt dasselbe Format.

### 1.2 Stack anlegen

1. *Stacks → Create stack*.
2. Umgebung: Host der Zentrale.
3. Stack-Name: **`ogm`**. Dockhand verwendet den Namen als Compose-Projektnamen. Davon hängen die
   Volume-Namen ab (`ogm_mariadb_data`, `ogm_redis_data`, `ogm_app_storage`), die die Backup-Skripte
   erwarten.
4. Compose-Inhalt: `deploy/server/compose.yaml` der gewünschten Version in den YAML-Editor kopieren,
   z. B. `https://raw.githubusercontent.com/DodoMoep/OPNsense-Gateway-Monitor/v1.0.1/deploy/server/compose.yaml`.
   Wird ein Release vor 1.0.1 verwendet, siehe den Hinweis unter
   [Fehlerbilder](#fehlerbilder).
5. Variablen im Variablen-Bereich rechts neben dem Editor eintragen. Mit dem Schlüssel-Symbol werden
   Werte als **Secret** markiert: Dockhand speichert sie verschlüsselt und zeigt sie danach als `***` an.

   | Variable | Wert (Beispiel) | Secret |
   |---|---|---|
   | `OGM_VERSION` | `1.0.1` (feste Version, kein `latest`) | nein |
   | `TZ` | `Europe/Berlin` | nein |
   | `APP_URL` | `https://monitor.example.com` | nein |
   | `APP_ENV` | `production` | nein |
   | `APP_DEBUG` | `false` | nein |
   | `APP_LOCALE` | `de` | nein |
   | `APP_DISPLAY_TIMEZONE` | `Europe/Berlin` | nein |
   | `TRUSTED_PROXIES` | LAN-IP des Reverse-Proxy-Hosts, z. B. `192.168.10.5` (siehe 1.4) | nein |
   | `SESSION_SECURE_COOKIE` | `true` (nur `false`, wenn ohne HTTPS getestet wird) | nein |
   | `HTTP_BIND` / `HTTP_PORT` | `0.0.0.0` / `8080` | nein |
   | `CACHE_STORE`, `QUEUE_CONNECTION`, `SESSION_DRIVER` | jeweils `redis` | nein |
   | `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | SMTP-Daten | nein |
   | `APP_KEY` | aus 1.1 | **ja** |
   | `DB_PASSWORD` | aus 1.1 | **ja** |
   | `DB_ROOT_PASSWORD` | aus 1.1 | **ja** |
   | `REDIS_PASSWORD` | aus 1.1 | **ja** |
   | `MAIL_PASSWORD` | SMTP-Passwort | **ja** |

   Eine vollständige Liste mit Erläuterungen steht in `deploy/server/.env.example`. Nicht gesetzte
   Werte fallen auf die Vorgaben im Compose-File zurück.
6. *Deploy immediately* aktivieren und *Create*.

Beim ersten Start legt `app` die Datenbank an. Migrationen laufen automatisch und gesperrt. Der
Healthcheck hat 120 Sekunden Startfrist. `worker`, `scheduler` und `nginx` starten erst, wenn `app`
*healthy* ist. Nach etwa zwei Minuten müssen alle sechs Container im Stack *healthy* bzw. *running* sein.

**Warum funktionieren Secret-Variablen?** Dockhand schreibt normale Variablen in die `.env` des Stacks,
Secrets übergibt es dagegen nur als Umgebungsvariablen an `docker compose`. Das Compose-File reicht
`APP_KEY`, `DB_PASSWORD`, `REDIS_PASSWORD` und `MAIL_PASSWORD` deshalb ausdrücklich an die Container
weiter (`environment:`). Die `.env` ist optional (`required: false`). Wer weitere Variablen als Secret
markiert, muss sie im Compose-File ebenfalls unter `environment:` des Ankers `x-app` ergänzen.

### 1.3 Ersten Administrator anlegen

1. Im Stack `ogm` den Container `ogm-app-1` öffnen, Aktion *Terminal*, Shell `sh`, Benutzer
   *container default*.
2. Ausführen:
   ```sh
   php artisan ogm:install --admin-email=admin@example.com
   ```
   Das generierte Passwort wird **einmalig** angezeigt.
3. Unter `APP_URL` anmelden und im Profil die Zwei-Faktor-Authentifizierung aktivieren.

Weitere Einrichtung: [first-steps.md](first-steps.md).

### 1.4 Reverse Proxy auf einem anderen Host (Nginx Proxy Manager)

Das ist der Normalfall: Der Stack bleibt unverändert, `nginx` veröffentlicht Port `HTTP_PORT` (8080) auf
dem Host der Zentrale, und der NPM auf dem anderen Host leitet dorthin weiter.

1. Stack-Variablen der Zentrale:

   | Variable | Wert |
   |---|---|
   | `TRUSTED_PROXIES` | LAN-IP des NPM-Hosts, z. B. `192.168.10.5` |
   | `HTTP_BIND` | optional die LAN-IP des Zentral-Hosts, z. B. `192.168.10.20` |
   | `APP_URL` | `https://monitor.example.com` |
   | `SESSION_SECURE_COOKIE` | `true` |

   Nach einer Änderung den Stack neu deployen. `nginx` liest `TRUSTED_PROXIES` nur beim Start.
2. Im NPM einen Proxy Host anlegen: Scheme `http`, Forward Hostname/IP = Host der Zentrale,
   Forward Port `8080`, SSL mit *Force SSL*. Unter *Advanced* `client_max_body_size 40m;` und
   `proxy_read_timeout 300s;` eintragen. Die einzelnen Schritte stehen in
   [reverse-proxy.md](reverse-proxy.md#nginx-proxy-manager-auf-einem-anderen-host).
3. Prüfen: Nach der Anmeldung über die Domain zeigt das Audit-Log die echte Client-IP. Steht dort die
   IP des NPM-Hosts oder eine Docker-Adresse (`172.x`), stimmt `TRUSTED_PROXIES` nicht. Die tatsächlich
   ankommende Adresse steht im Log des Containers `ogm-nginx-1` (erste Spalte).

Port 8080 sollte nur vom NPM-Host erreichbar sein (Host-Firewall, Kette `DOCKER-USER`, siehe
[reverse-proxy.md](reverse-proxy.md#nginx-proxy-manager-auf-einem-anderen-host)).

### 1.5 Variante: Reverse Proxy im selben Docker-Host

Läuft der Reverse Proxy (Traefik, Caddy, Nginx Proxy Manager …) als Container auf demselben Host,
kann `nginx` statt eines veröffentlichten Ports an dessen Netz angehängt werden. Im YAML-Editor
den Dienst `nginx` und den Abschnitt `networks` so anpassen:

```yaml
  nginx:
    # ... unverändert bis auf:
    # ports: entfernen
    networks: [backend, egress, proxy]

networks:
  backend:
    internal: true
  egress: {}
  proxy:
    external: true
    name: proxy        # Name des vorhandenen Proxy-Netzes
```

Ziel im Reverse Proxy ist `http://ogm-nginx-1:8080`. In `TRUSTED_PROXIES` muss das Subnetz des
Proxy-Netzes stehen (`docker network inspect proxy`). Details: [reverse-proxy.md](reverse-proxy.md).

### 1.6 Alternative: Git-Stack

Statt den Inhalt zu kopieren, kann Dockhand das Compose-File direkt aus dem Repository beziehen:

| Feld | Wert |
|---|---|
| *Repository* | `https://github.com/DodoMoep/OPNsense-Gateway-Monitor.git` |
| *Branch* | `main` |
| *Compose file path* | `deploy/server/compose.yaml` |
| *Auto-sync* | aus (siehe unten) |

Die Variablen werden wie in 1.2 im Stack hinterlegt. Sie stehen nicht im Repository.

Hinweise:

* `main` ist der Entwicklungsstand. Welche Software läuft, bestimmt trotzdem `OGM_VERSION`. Das
  Compose-File selbst kann sich auf `main` aber ändern. Deshalb *Auto-sync* aus lassen und vor einem
  Sync die Änderungen in `deploy/server/compose.yaml` und das [CHANGELOG](../CHANGELOG.md) prüfen.
* Die Proxy-Variante (zweites Compose-File `compose.proxy.yaml`) ist mit Git-Stacks nicht getestet.
  Für 1.5 einen internen Stack verwenden.

## 2. Collector (je Standort)

### 2.1 Collector in der Zentrale anlegen

*Collector → Neuer Collector*, Standort und Puffergrößen wählen, speichern. Die Seite zeigt danach das
**einmalige Registrierungstoken** (24 Stunden gültig) und ein fertiges Compose-File an.

### 2.2 Stack anlegen

1. *Stacks → Create stack*, Umgebung: Collector-Host des Standorts.
2. Stack-Name: z. B. `ogm-collector-hamburg`.
3. Compose-Inhalt: `deploy/collector/compose.yaml` der gewünschten Version, z. B.
   `https://raw.githubusercontent.com/DodoMoep/OPNsense-Gateway-Monitor/v1.0.1/deploy/collector/compose.yaml`.
   Alternativ das in der Zentrale angezeigte Compose-File verwenden. Dort steht das Token bereits fest
   im YAML, und `image:` muss auf eine feste Version gesetzt werden.
4. Variablen:

   | Variable | Wert | Secret |
   |---|---|---|
   | `OGM_VERSION` | gleiche Version wie die Zentrale, z. B. `1.0.1` | nein |
   | `TZ` | Zeitzone des Standorts | nein |
   | `SERVER_URL` | `https://monitor.example.com` (= `APP_URL` der Zentrale) | nein |
   | `COLLECTOR_TOKEN` | Registrierungstoken aus 2.1 | **ja** |
   | `LOG_LEVEL` | `info` | nein |

5. *Deploy immediately*, *Create*.
6. In den Container-Logs (`collector`) erscheinen nacheinander `registered`, `configuration applied`
   und `pollers started`. In der Zentrale wird der Collector *online*.
7. Der Firewall den Modus *Collector Monitoring* und diesen Collector zuweisen.
8. `COLLECTOR_TOKEN` danach im Stack löschen. Der Collector nutzt dann eigene, widerrufbare
   Zugangsdaten aus seinem Volume.

Der Collector veröffentlicht keine Ports und braucht keinen Docker-Socket. Er benötigt nur ausgehend
HTTPS zur Zentrale und Zugriff auf die API der lokalen Firewall(s).

**Volume `collector_data` nicht löschen.** Es enthält Identität, Zugangsdaten und den Offline-Puffer.
Wird es gelöscht, muss der Collector mit neuem Token neu registriert werden, und noch nicht übertragene
Daten gehen verloren. Beim Entfernen eines Stacks in Dockhand die Option zum Löschen der Volumes daher
nicht wählen.

## 3. Updates

### Neue Version einspielen

1. **Zentrale zuerst**, danach die Collector (gleiche oder ältere Collector-Versionen sind
   kompatibel, siehe [updates.md](updates.md#kompatibilität)).
2. Vorher ein Backup erstellen (Abschnitt 4).
3. Im Stack `ogm` die Variable `OGM_VERSION` auf die neue Version setzen und neu deployen, dabei
   *Re-pull images* aktivieren. Migrationen laufen beim Start von `app` automatisch.
4. Danach in jedem Collector-Stack `OGM_VERSION` ebenso anpassen und neu deployen.

Ein Rollback ist nur zusammen mit dem Datenbank-Backup von vor dem Update möglich, siehe
[updates.md](updates.md#rollback).

### Automatische Updates in Dockhand

Die automatischen Updates von Dockhand tauschen nur Images mit **gleichem Tag und neuem Digest** aus.
Bei fester `OGM_VERSION` betrifft das die Anwendungs-Images praktisch nicht. Versionssprünge erfolgen
immer bewusst über `OGM_VERSION`.

Empfehlungen:

* `mariadb:11.8` und `redis:8-alpine` erhalten über gleiche Tags Patch-Updates. Wer das automatisch
  zulässt, sollte vorher regelmäßige Backups eingerichtet haben.
* *Block updates with vulnerabilities* mindestens auf *Critical or High* stellen.
* Die von Dockhand angezeigten *Newer version tags* sind nur Hinweise. Neue Versionen werden nicht
  automatisch eingespielt.

## 4. Backup und Restore

Inhalt und Verfahren beschreibt [backup-restore.md](backup-restore.md). Mit Dockhand ist Folgendes zu
beachten:

* Die Skripte `scripts/backup-server.sh` und `scripts/restore-server.sh` laufen auf dem **Docker-Host**
  in dem Verzeichnis, in dem das Compose-File des Stacks liegt. Wo Dockhand die Stack-Dateien ablegt,
  hängt von der Dockhand-Installation ab (Datenverzeichnis bzw. *Remote stacks directory* der Umgebung).
  Alternativ die Skripte in einem eigenen Verzeichnis mit einer Kopie von `compose.yaml` und einer
  `.env` ausführen, die alle Werte enthält. Der Projektname muss `ogm` sein.
* Als Secret markierte Werte stehen **nicht** in der `.env` des Stacks und fehlen daher im
  Backup-Ordner (`env`). `APP_KEY` und die Passwörter getrennt sichern (siehe 1.1).
* Datenbank, Redis und `app_storage` liegen in den Volumes `ogm_mariadb_data`, `ogm_redis_data` und
  `ogm_app_storage`. Ein Volume-Backup ohne die Skripte ist nur bei gestopptem Stack konsistent.

## Fehlerbilder

| Symptom | Ursache / Lösung |
|---|---|
| Deploy bricht mit `DB_PASSWORD must be set` oder `REDIS_PASSWORD must be set` ab | Variable fehlt im Stack. |
| `app` startet neu, Log: `APP_KEY is not set` | `APP_KEY` fehlt oder ist bei Release 1.0.0 nur als Secret gesetzt (siehe nächste Zeile). |
| Mit Release 1.0.0 kommen Secret-Variablen nicht im Container an bzw. Deploy meldet fehlende `.env` | Das Compose-File von 1.0.0 liest Werte nur aus `.env`. Das `compose.yaml` von `main` oder einem neueren Release verwenden (es reicht Secrets weiter und braucht keine `.env`), oder die Werte nicht als Secret markieren. |
| `app` bleibt *starting* | Die ersten Migrationen dauern. Healthcheck-Startfrist 120 s abwarten, dann Logs von `app` und `mariadb` prüfen. |
| Anmeldung schlägt fehl (Seite lädt neu), Links zeigen auf `http://` | `TRUSTED_PROXIES` enthält nicht die Adresse, mit der der NPM ankommt (Log von `ogm-nginx-1`, erste Spalte), oder der Stack wurde danach nicht neu deployt. Ohne HTTPS zusätzlich `SESSION_SECURE_COOKIE=false`. |
| Seite lädt ohne CSS | `APP_URL` passt nicht zur aufgerufenen Adresse. |
| Volumes heißen anders als `ogm_…` | Stack wurde nicht `ogm` genannt. Backup-Skripte mit passendem Projektnamen ausführen oder Stack-Namen beibehalten. |
| Port 8080 belegt | `HTTP_PORT` ändern. Dockhand selbst nutzt standardmäßig Port 3000. |
| Collector meldet `registration failed` | Token abgelaufen (24 h) oder bereits verwendet. In der Zentrale neues Token erzeugen. |

Weitere Hinweise: [troubleshooting.md](troubleshooting.md).

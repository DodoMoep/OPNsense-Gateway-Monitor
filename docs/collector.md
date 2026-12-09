# Collector

Der Collector ist ein eigenständiger Go-Container ohne weitere Dienste. Er fragt die lokale(n)
OPNsense-Firewall(s) ab, puffert alle Ergebnisse in SQLite und überträgt sie ausschließlich **ausgehend**
per HTTPS an die Zentrale. Keine eingehenden Ports, kein Docker-Socket, keine Remote-Befehle.

## Installation am Standort

1. In der Zentrale *Collector → Neuer Collector* (Standort, Puffer, Batch-Größe, Heartbeat).
   Nach dem Speichern erscheinen das **einmalige Registrierungstoken** (24 h gültig) und ein fertiges
   `docker-compose.yml`.
2. Am Standort (Linux-Host/VM mit Docker, amd64 oder arm64):
   ```bash
   mkdir -p /opt/ogm-collector && cd /opt/ogm-collector
   # compose.yaml aus der UI kopieren oder deploy/collector/compose.yaml verwenden
   cp .env.example .env     # SERVER_URL, COLLECTOR_TOKEN, OGM_VERSION (feste Version!)
   docker compose up -d
   docker compose logs -f   # "registered", "configuration applied", "pollers started"
   ```
3. In der Zentrale der Firewall den Modus *Collector Monitoring* und diesen Collector zuweisen.
4. Nach erfolgreicher Registrierung wird `COLLECTOR_TOKEN` ignoriert; er kann aus `.env` entfernt werden.

### Secrets und Schlüssel

| Variable | Zweck |
|---|---|
| `COLLECTOR_TOKEN` / `COLLECTOR_TOKEN_FILE` | einmaliges Registrierungstoken |
| `COLLECTOR_ENCRYPTION_KEY_FILE` | 32-Byte-Datenschlüssel (Base64) für lokal gespeicherte Identität und Konfiguration (inkl. Firewall-API-Zugangsdaten). **Empfohlen** als Docker Secret: `openssl rand -base64 32` |
| `SERVER_CA_FILE` | eigene CA für das Serverzertifikat |

Ohne Schlüsseldatei erzeugt der Collector `/data/keys/data.key` (Modus 0600). Das schützt vor
versehentlicher Offenlegung (z. B. nur DB-Datei kopiert), aber nicht vor jemandem mit Vollzugriff auf das
Volume. Beispiel mit Docker Secret:

```yaml
services:
  collector:
    environment:
      COLLECTOR_ENCRYPTION_KEY_FILE: /run/secrets/collector_key
      COLLECTOR_TOKEN_FILE: /run/secrets/collector_token
    secrets: [collector_key, collector_token]
secrets:
  collector_key: { file: ./secrets/collector_key }
  collector_token: { file: ./secrets/collector_token }
```

## Betrieb

* **Zentrale Konfiguration**: Firewalls, Zugangsdaten, Intervalle, TLS, Funktionen, Pufferdauer/-größe,
  Batch-Größe, Parallelität, Heartbeat. Prüfung alle 60 s (ETag), Änderungen erhöhen die Version.
  Die zuletzt gültige Konfiguration wird verschlüsselt lokal gespeichert – der Collector arbeitet nach
  einem Neustart auch ohne Verbindung zur Zentrale weiter.
* **Heartbeat** (30 s): Version, Architektur, Laufzeit, Konfigurationsversion, Firewalls, ausstehende
  Datensätze, Puffergröße, ältester ausstehender Datensatz, letzte Synchronisierung, freier Speicher,
  Gesundheit, Zeitstempel (→ Zeitabweichung, Warnung > 5 s).
* **Rotation**: *Zugangsdaten rotieren* in der UI → beim nächsten Heartbeat holt der Collector ein neues
  Token; das alte wird beim ersten Einsatz des neuen widerrufen (kein Aussperren bei verlorener Antwort).
* **Widerruf / Deaktivierung**: sofort wirksam; der Collector puffert weiter lokal und meldet `failed`.
* **Healthcheck**: `ogm-collector healthcheck` liest `/data/health.json` (Status `ok`/`degraded`/`failed`).

## Offline-Betrieb und Synchronisierung

* Jede Abfrage wird **vor** der Übertragung transaktional in SQLite (WAL, `synchronous=FULL`) gespeichert.
* Batches erhalten eine ID, die **vor** dem Senden gespeichert wird. Geht die Bestätigung verloren, wird
  derselbe Batch erneut gesendet; der Server antwortet idempotent. Lokal gelöscht wird erst nach
  bestätigter dauerhafter Speicherung (*at-least-once*, keine Duplikate dank `record_id` und
  fachlicher Schlüssel).
* Wiederholung mit exponentiellem Backoff + Jitter, gzip-Kompression, konfigurierbare Batch-Größe/Parallelität.
* Logs: persistente Watermarks je Stream, 75 Minuten Überlappung, bereits gesendete Zeilen werden per
  Fingerprint übersprungen. Wenn die Firewall Logs rotiert hat, bevor sie gelesen wurden, wird eine
  Datenlücke gemeldet.
* Die Zentrale verarbeitet nachgelieferte Daten mit **ursprünglichem Erfassungszeitpunkt** und
  separatem Empfangszeitpunkt; daraus entstehende Ereignisse sind als „historisch“ markiert und lösen
  standardmäßig keine Alarmflut aus (optional Offline-Zusammenfassung).

### Puffergrenzen

Zielpuffer 30 Tage, maximal `buffer_max_mb`. Wird eine Grenze erreicht oder fehlt Speicherplatz
(< 100 MB frei), werden die **ältesten** nicht synchronisierten Datensätze verworfen – niemals still:
Jeder Verwurf wird als Datenlücke (Firewall, Datentyp, Zeitraum, Grund) gespeichert, mit dem nächsten
Heartbeat gemeldet und in der UI angezeigt.

## Szenarien

| Szenario | Verhalten |
|---|---|
| WAN/VPN zur Zentrale weg | lokale Erfassung läuft weiter; Sync nach Wiederkehr |
| Zentrale down / Wartung | wie oben; Server markiert Collector als offline (nicht: Standort ausgefallen) |
| Collector-Neustart während Ausfall | Identität, Konfiguration, Puffer und Watermarks bleiben erhalten |
| Firewall nicht erreichbar | `poll_error`-Datensätze; Gateways in der Zentrale „unbekannt“, kein Gateway-Ausfall |
| Stromausfall Firewall + Collector | persistente Daten bleiben; Nachimport der Firewall-Logs; nicht rekonstruierbare Zeiträume als Lücke sichtbar |

## Backup

`scripts/backup-collector.sh` erzeugt eine konsistente Kopie per `VACUUM INTO` (auch bei laufendem Betrieb
mit WAL). Den Datenschlüssel (Docker Secret oder `/data/keys`) separat sichern.

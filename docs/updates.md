# Updates, Migration, Rollback, Kompatibilität

## Update der Zentrale

```bash
cd /opt/ogm
scripts/backup-server.sh ./backups/pre-update      # immer vorher
sed -i 's/^OGM_VERSION=.*/OGM_VERSION=1.1.0/' .env
docker compose pull
docker compose up -d
```
`app` führt Migrationen einmalig und gesperrt (`migrate --isolated`) aus; `worker`/`scheduler` starten erst
nach gesundem `app`. Für längere Migrationen optional vorher Wartungsmodus:
```bash
docker compose exec app php artisan down --retry=60
# Update …
docker compose exec app php artisan up
```

## Update auf 1.1 (Benachrichtigungssystem)

Die Migration `2026_12_10_000100_extend_notification_system` überführt bestehende Einstellungen:

* Das globale Standard-Versandprofil *„Server mail settings (.env)“* nutzt die bisherigen `MAIL_*`-Werte.
* E-Mail-Kanäle werden zu Empfängern plus je einer Empfängergruppe (Name des Kanals), die den bisherigen
  Regeln als To zugeordnet ist; Webhook-Kanäle werden zu Webhook-Versandprofilen.
* Eskalationskanäle werden zur ersten Eskalationsstufe; der Zustand „sent“ heißt jetzt „accepted“.
* `events.customer_id` wird nullable (Systemereignisse).

Die Migration ist vorwärtsgerichtet; vor dem Update ein Backup erstellen.

## Rollback

Migrationen sind vorwärtsgerichtet. Rollback = vorheriges Image **und** Datenbank-Backup von vor dem Update:
```bash
sed -i 's/^OGM_VERSION=.*/OGM_VERSION=1.0.0/' .env
scripts/restore-server.sh ./backups/pre-update
```
Daten seit dem Backup gehen verloren; Collector-Daten werden erneut synchronisiert (Idempotenz).

## Collector

Kein automatisches Update (kein Docker-Socket). Je Standort:
```bash
sed -i 's/^OGM_VERSION=.*/OGM_VERSION=1.1.0/' .env && docker compose pull && docker compose up -d
```
Puffer und Identität bleiben im Volume erhalten.

## Kompatibilität

* Collector ↔ Server über **Protokollversion** (`protocol_version`, aktuell 1). Der Server lehnt nicht
  unterstützte Versionen bei der Registrierung ab und zeigt inkompatible Collector im *Systemstatus*.
* Regel: Server zuerst aktualisieren; ein Server unterstützt mindestens die Protokollversion der
  vorherigen Minor-Version.
* Image-Tags: `1.2.3` (empfohlen), `1.2`, `1`, `latest` (nur stabile Releases), `main` (Entwicklung).

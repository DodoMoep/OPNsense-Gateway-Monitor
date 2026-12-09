# Backup und Restore

## Was gesichert werden muss

| Bestandteil | Warum |
|---|---|
| MariaDB (`mariadb_data`) | alle fachlichen Daten |
| `.env` inkl. **`APP_KEY`** | ohne Key keine Entschlüsselung von API-Zugangsdaten, 2FA, Versandprofilen (SMTP-/Graph-Zugangsdaten) |
| `app_storage` | CA-Dateien, private Ablage, temporäre Berichtsdateien (PDF/CSV) |
| `redis_data` | Queue (noch nicht verarbeitete Jobs); bei Verlust werden Polls/Analysen neu angestoßen |
| Collector: `collector_data` + Datenschlüssel | nicht synchronisierte Daten, Identität |

## Zentrale

```bash
cd /opt/ogm
/pfad/zum/repo/scripts/backup-server.sh ./backups/$(date +%F)
```
Erstellt `database.sql.gz` (konsistent mit `--single-transaction`), `redis.tgz`, `storage.tgz`, `env`
(Rechte 600) und `SHA256SUMS`. Für Automatisierung per cron/systemd-Timer ausführen und das Verzeichnis
verschlüsselt extern ablegen.

Restore (z. B. auf neuem Host nach Totalverlust):
```bash
mkdir -p /opt/ogm && cd /opt/ogm && cp /pfad/compose.yaml .
/pfad/zum/repo/scripts/restore-server.sh /pfad/backup
```
Das Skript prüft die Prüfsummen, stellt Volumes und Datenbank wieder her und startet den Stack; ausstehende
Migrationen laufen automatisch. Gleiche oder neuere Image-Version verwenden.

**Getestet**: CI führt bei jedem Lauf `scripts/ci/e2e.sh` aus (Stack starten → Admin + Daten anlegen →
Backup → `docker compose down -v` → Restore → Daten prüfen).

## Hostmigration

Backup auf altem Host → Restore auf neuem Host → DNS/Proxy umstellen. Collector verbinden sich über
`SERVER_URL` neu und übertragen ihren Puffer; keine Datenverluste, solange die Pufferdauer reicht.

## Collector

```bash
cd /opt/ogm-collector
/pfad/zum/repo/scripts/backup-collector.sh ./backups
```
`ogm-collector backup` nutzt `VACUUM INTO` (konsistent trotz WAL, im laufenden Betrieb). Restore eines
einzelnen Collectors: Container stoppen, Datei als `/data/collector.db` ins Volume kopieren (WAL-Dateien
`collector.db-wal/-shm` entfernen), Datenschlüssel bereitstellen, starten. Alternativ: neuen Collector mit
frischem Registrierungstoken anlegen – historische, bereits synchronisierte Daten liegen in der Zentrale.

## Benachrichtigungen

Versandprofile, Empfänger, Gruppen, Regeln, Vorlagen (mit Versionen), Berichtspläne, Störungen und das
Versandprotokoll liegen in der Datenbank und sind im Datenbank-Backup enthalten. Die Redis-Queue enthält
nur Aufträge; der Zustand jeder Nachricht steht in der Datenbank. Nach einem Restore nimmt der Scheduler
offene Nachrichten wieder auf; Nachrichten, die beim Backup gerade gesendet wurden, erscheinen als
„Zustellung unklar“ und werden nicht automatisch erneut gesendet.

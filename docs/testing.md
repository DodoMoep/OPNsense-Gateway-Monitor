# Tests

## Automatisiert

| Bereich | Tests |
|---|---|
| Parser, Zeitumrechnung (DST), Paginierung, Fingerprint, Intervalle, TOTP, Validator, SSRF | `server/tests/Unit` |
| Ingestion mit realen 26.7-Fixtures inkl. Szenario H | `RealFixtureIngestionTest` |
| Failover-Szenarien A/B, „keeping“, manuelle Wechsel, Routing-Tabelle, unbekannter Beginn | `FailoverScenarioTest` |
| Collector-Protokoll: Registrierung, ETag, Heartbeat, Batch-Idempotenz (Szenario I), gzip, Rotation | `CollectorProtocolTest` |
| Offline: Collector offline + Nachsync (C/E), Stromausfall-Lücke (J), Firewall down (G) | `OfflineScenarioTest` |
| Mock-OPNsense: 200 gültig/ungültig, 401/403/404/429/500, Redirect, Verbindungsfehler, Paginierung | `DirectMonitoringTest` |
| Statistik, Wartung/SLA, Aggregation, Aufbewahrung | `StatisticsAndRetentionTest` |
| Benachrichtigungen: Mindestdauer, Wartung, historisch, Recovery, Eskalation, Signatur | `NotificationTest` |
| Mandanten, API, Health | `TenancyAndApiTest` |
| Alle Seiten DE/EN, Formulare, Rollen, Login/2FA/Rate-Limit | `WebInterfaceTest` |
| Collector: Client/TLS/Redirect/Fehlerklassen, Pager, SQLite (Neustart, Limits, Backup), Secrets, Agent-Integration (C, E, F, G, I), Protokollvertrag | `collector/**/_test.go`, `collector/tests` |
| Compose-Stack, Backup → Löschen → Restore | `scripts/ci/e2e.sh` (CI) |

Fixtures: `test-fixtures/opnsense/real-26.7` (reale, anonymisierte Exporte, öffentliche IPs nach
203.0.113.0/24, Hostnamen ersetzt) und `test-fixtures/opnsense/synthetic` (synthetisch, gekennzeichnet).
Synthetische Logzeilen in Tests sind als solche kommentiert.

## Nicht durchgeführte Tests (offen)

* **Keine Tests gegen eine reale OPNsense-Firewall** aus der Entwicklungsumgebung (kein Zugang).
* Szenario D (VPN down, Internet vorhanden) ist nur indirekt abgedeckt: Der Collector überträgt über
  `SERVER_URL`; ein alternativer HTTPS-Pfad ergibt sich nur, wenn `SERVER_URL` über das Internet erreichbar ist.
* Lasttests mit vielen Firewalls.

## Checkliste für den Realtest (OPNsense 26.7)

1. API-Benutzer gemäß [opnsense-api.md](opnsense-api.md), Verbindungstest: alle 7 Funktionen „Unterstützt“.
2. Gateway-Status, Default-Gateway und Gruppen stimmen mit der OPNsense-GUI überein.
3. WAN1 trennen → Ausfall (bestätigt), Failover zu WAN3, nach Wiederverbindung Failback, Dauern plausibel.
4. Mehrstufig WAN1 → WAN3 → WAN2 → WAN3 → WAN1 (WAN3 zwischendurch trennen) → eine Episode, Dauer je Gateway.
5. Collector-Modus: Verbindung zur Zentrale 30 min sperren → Collector puffert; danach vollständige Sync,
   keine Duplikate, Originalzeiten.
6. Collector-Container während Offline-Phase neu starten → nichts geht verloren.
7. Firewall-API sperren → Firewall „nicht erreichbar“, Gateways „unbekannt“, kein Gateway-Ausfall.
8. Gateway-Gruppe mit nicht existierendem Mitglied → Warnung, keine Änderung an der Firewall.
9. Ergebnisse in `IMPLEMENTATION_STATUS.md` (Abschnitt *Verification*) eintragen.

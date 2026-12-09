# Troubleshooting

| Symptom | Prüfen |
|---|---|
| `app` wird nicht healthy | `docker compose logs app` – fehlt `APP_KEY`? DB/Redis-Passwort falsch? `docker compose exec app php artisan ogm:health --ready` |
| Login-Seite lädt ohne CSS | nginx- und server-Image müssen dieselbe `OGM_VERSION` haben |
| Weiterleitungen auf `http://` hinter Proxy, Audit-Log zeigt Proxy-IP | `TRUSTED_PROXIES` enthält nicht die Adresse, mit der der Proxy beim `nginx`-Container ankommt (Log von `nginx` prüfen), oder `nginx` wurde danach nicht neu erstellt; `APP_URL` mit `https://` |
| Firewall „Nicht erreichbar“ | *Firewall → API-Diagnose*: `network_error` (Route/VPN/Firewall-Regel), `timeout`, `tls_error` (CA hinterlegen) |
| Capability `forbidden` | fehlendes OPNsense-Privileg ([opnsense-api.md](opnsense-api.md)) |
| Capability `auth_error` | Key/Secret falsch oder Benutzer deaktiviert |
| Capability `blocked_target` | Ziel-IP gesperrt (z. B. Loopback/Link-Local) – absichtlich |
| Gateways „veraltet“ | keine Statusdaten seit > 3 Intervallen: Worker läuft? (`docker compose ps`, *Systemstatus → Queues*) |
| Gateways „unbekannt“ | Firewall nicht erreichbar oder Collector offline – kein Gateway-Ausfall |
| Keine Ausfälle trotz Störung | Gateway-Monitoring (dpinger) an der Firewall aktiv? System-Log-Stream liefert Daten? (*Synchronisierung*) |
| Falsche Ausfallzeiten (±1 h) | Zeitzone der Firewall im Monitor prüfen |
| Datenlücke „log_rotated“ | Logs wurden auf der Firewall rotiert, bevor sie gelesen wurden (lange Offline-Zeit) – nicht rekonstruierbar |
| Collector registriert nicht | Token abgelaufen/benutzt → neues Token; `SERVER_URL` erreichbar? eigene CA → `SERVER_CA_FILE` |
| Collector „rejected“ | widerrufen oder deaktiviert → neues Registrierungstoken ausstellen |
| Collector-Rückstau wächst | Zentrale erreichbar? Batch-Größe/Parallelität erhöhen; Fehlermeldungen in `docker compose logs collector` |
| Zeitabweichung > 5 s | NTP auf Collector-Host prüfen |
| Scheduler „läuft nicht“ | `docker compose logs scheduler`; nur eine Scheduler-Instanz |
| Benachrichtigungen fehlen | *Benachrichtigungen → Zustellungen*: `suppressed (historical / maintenance / no_problem_notified)`, `cancelled (condition_resolved)` bei Mindestdauer |

## Nützliche Befehle

```bash
docker compose exec app php artisan ogm:health --ready
docker compose exec app php artisan ogm:import-logs <firewall-id> --from=2026-12-01 --rebuild
docker compose exec app php artisan queue:failed
docker compose exec app php artisan queue:retry all
docker compose exec app php artisan ogm:aggregate --hours=168
docker compose exec collector /usr/local/bin/ogm-collector healthcheck
```

## Benachrichtigungen

Siehe [notifications.md – Fehlerbehebung](notifications.md#fehlerbehebung) und
[notifications-graph.md](notifications-graph.md). Erste Anlaufstelle ist das **Versandprotokoll**: Es
zeigt je Nachricht Status, Grund einer Unterdrückung, Regelauflösung, jeden Versuch mit HTTP-Code,
Request-ID und Fehlermeldung (ohne Geheimnisse).

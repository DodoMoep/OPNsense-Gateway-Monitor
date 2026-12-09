# Architektur

```
                         ┌──────────────────────────── Zentrale (Docker Compose) ───────────────────────────┐
 Browser ──HTTPS──► Reverse Proxy ──► nginx ──FastCGI──► app (php-fpm, Laravel)                             │
 Zabbix  ──HTTPS──►                                       │   ├─ WebGUI (Blade/Bootstrap)                    │
                                                          │   ├─ REST API /api/v1 (Sanctum)                  │
                                                          │   └─ Collector-Protokoll /api/v1/collector/*     │
                                                          ├─► worker   (queue:work – Polls, Analysen, Mails) │
                                                          ├─► scheduler (schedule:work – Takt, Aggregation)  │
                                                          ├─► MariaDB  (nur internes Netz)                   │
                                                          └─► Redis    (Queue/Cache/Locks, internes Netz)    │
                         └────────────────────────────────────────────────────────────────────────────────┘
          ▲ Direct Monitoring: worker ──HTTPS (lesend)──► OPNsense-API
          │
          └── Collector Monitoring: Collector (Standort) ──HTTPS-Push──► Zentrale
                                     └──HTTPS (lesend, lokal)──► OPNsense-API
```

## Komponenten

| Komponente | Aufgabe |
|---|---|
| `app` | WebGUI, REST API, Collector-Endpunkte, Migrationen beim Start (`--isolated`, nie parallel) |
| `worker` | Queues `polling` (Direct-Abfragen, Lognachimport), `notifications`, `default` (Analysen) |
| `scheduler` | Alle 10 s fällige Polls, minütlich Staleness/Offline/Benachrichtigungen, stündlich Aggregation, täglich Aufbewahrung |
| `nginx` | Statische Assets, FastCGI zu `app`, kein PHP-Code im Image |
| Collector | Go-Binary, lokale Abfrage, SQLite-Puffer (WAL), ausgehender HTTPS-Push, keine eingehenden Ports |

## Gemeinsame Datenverarbeitung (ADR-0002)

Beide Modi liefern **Beobachtungsdatensätze** (`record_id`, `firewall_id`, `kind`, `observed_at`, Rohpayload).
Der Server verarbeitet sie in `App\Ingestion\IngestionService`:

1. Idempotenz über `record_id` (`ingested_records`) und fachliche Schlüssel (Messwert je Gateway/Zeitpunkt, Log-Fingerprint, Snapshot-Hash).
2. Prozessoren: Gateway-Status, Routing-Tabelle, Logzeilen, Gateway-/Gruppen-/Routing-Konfiguration, Abfragefehler.
3. Abgeleitete Daten (deterministischer Replay ab dem ältesten neuen Zeitpunkt):
   `OutageAnalyzer` (Ausfälle aus ALERT/MONITOR), `FailoverAnalyzer` (Routenwechsel → Failover/Failback/Episoden),
   `GroupEvaluator` (abgeleiteter Tier), `ConfigurationAnalyzer` (Warnungen), `DataGapService` (Lücken).
4. `EventRecorder` erzeugt Ereignisse mit stabilen Dedup-Schlüsseln → Benachrichtigungen.

Verspätete Daten (Collector-Rückstau, Nachimport) werden dadurch korrekt in die Historie einsortiert, ohne Duplikate.

## Monitoring-Modi

* **Direct**: `PollScheduler` verteilt Abfragen über das Intervall, `PollFirewall` ist je Firewall+Datentyp eindeutig (keine Parallelabfragen), Fehler → Backoff mit Jitter.
* **Collector**: eine Goroutine je Firewall+Datentyp, Ergebnisse landen zuerst transaktional in SQLite, Synchronisierung asynchron.
* **Hybrid**: Modus je Firewall. Parallele Erfassung (Collector + Direct) nur explizit (`allow_parallel_collection`), Messwerte werden innerhalb eines halben Intervalls dedupliziert.

## Zeit

UTC in Datenbank und API. Logzeitstempel der OPNsense haben keinen Offset und werden mit der Firewall-Zeitzone (Fallback Standort/Kunde) umgerechnet; Sommerzeit-Mehrdeutigkeiten über die Logreihenfolge aufgelöst (ADR-0004). Anzeige in der Zeitzone des Benutzers.

## Mandanten

Kunde → Standort → Firewall → Gateways/Gruppen/Messwerte/Ereignisse/Ausfälle. Jede Abfrage nutzt `scopeVisibleTo($user)` (Trait `TenantScoped`), zusätzlich zu Spatie-Rollen. Fremde Objekte liefern 404.

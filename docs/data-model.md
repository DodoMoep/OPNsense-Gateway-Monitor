# Datenmodell

MariaDB (utf8mb4, InnoDB), alle Zeitstempel in UTC. Migrationen unter `server/database/migrations`.

## Stammdaten

| Tabelle | Inhalt | Schlüssel/Indizes |
|---|---|---|
| `users`, `roles`, `permissions` (+ Spatie-Pivots) | Benutzer, Rollen, Rechte; 2FA-Secret und Wiederherstellungscodes verschlüsselt | `email` unique |
| `user_scopes` | Mandantenzuordnung (Kunde oder einzelner Standort) | `(user, customer, site)` |
| `customers`, `sites` | Kunde → Standort | `customer_number` unique, `(customer_id, code)` unique |
| `firewalls` | API-URL, verschlüsselte Zugangsdaten, Modus, Collector, TLS/CA, Timeout, Intervalle, Zeitzone, Erreichbarkeit, letzte Kontakte | `(customer_id, site_id)`, `(monitoring_mode, is_enabled)` |
| `firewall_capabilities` | Capability-Matrix je Funktion | `(firewall_id, capability)` unique |
| `collectors`, `collector_credentials`, `collector_configurations` | Collector, Token-**Hashes**, secret-freie Konfigurationsversionen | `uuid` unique, `token_hash` unique, `(collector_id, version)` unique |
| `gateways` | Identität = OPNsense-UUID; Name/IP sind Attribute | `(firewall_id, uuid)` unique |
| `gateway_addresses` | Historie von Namen, Gateway-IP, Monitoring-IP (DHCP-Wechsel ≠ neues Gateway) | `(gateway_id, kind, value)` unique |
| `gateway_groups`, `gateway_group_members` | Gruppen, Mitglieder je Tier, fehlende Mitglieder | `(firewall_id, uuid)`, `(group, name, tier)` unique |

## Konfiguration (Historie)

`firewall_configuration_snapshots` (Rohpayload je Hash), `gateway_configuration_snapshots`
(normalisiert inkl. konfigurierter **und** effektiver Grenzwerte, Diff zum Vorgänger),
`gateway_group_configuration_snapshots`.

## Monitoring

| Tabelle | Inhalt |
|---|---|
| `gateway_measurements` | RTT, RTTd, Loss, Originalstatus je Messung (`(gateway_id, measured_at)` unique, Aufbewahrung 90 Tage) |
| `gateway_status_history` | Zustandssegmente; Lücken > Stale-Schwelle bleiben unbekannt |
| `routing_snapshots` | Default-Routen je Adressfamilie, nur bei Änderung neue Zeile |
| `firewall_availability_history`, `collector_availability_history` | Erreichbarkeitssegmente |
| `collector_heartbeats` | Heartbeats (30 Tage) |

## Ereignisse

`raw_logs` (Fingerprint unique je Firewall, lokale und UTC-Zeit, Mehrdeutigkeits-Flag), `events`
(Dedup-Schlüssel unique, historisch-Flag), `gateway_outages` (Beginn nullable = unbekannt),
`route_changes` (Fakten aus Log/Tabelle), `failover_episodes`, `failover_events` (Schritte),
`data_gaps`, `configuration_warnings`.

## Synchronisierung

`sync_states` (Watermarks je Stream und Quelle), `ingested_records` (`record_id` unique – Idempotenz),
`collector_batches` (Batch-ID je Collector unique, gespeichertes Ergebnis für Wiederholungen),
`import_runs`, `monitoring_runs`.

## Statistik, Benachrichtigung, Verwaltung

`gateway_statistics_{hourly,daily,monthly}` (`(gateway_id, period_start)` unique),
`notification_channels` (Konfiguration verschlüsselt), `notification_rules`, `notification_channel_rule`,
`notification_deliveries` (Dedup-Schlüssel unique), `maintenance_windows`, `audit_logs`, `settings`,
`system_runs`.

## Bewusste Abweichungen vom Entwurf

* `ingested_records` und `system_runs` zusätzlich (Idempotenz bzw. Nachweis von Aggregation/Bereinigung).
* `user_scopes` statt separater Kunden-/Standort-Pivots (eine Tabelle für beide Ebenen).
* Routing-Snapshots speichern nur Default-Routen-Änderungen; die vollständige aktuelle Tabelle liegt an der
  Firewall (`latest_routes`), um 30-s-Vollkopien zu vermeiden.

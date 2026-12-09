# REST API

Vollständige Beschreibung: [api/openapi.yaml](api/openapi.yaml) (OpenAPI 3.1, z. B. mit Swagger UI oder
Redocly anzeigen).

## Authentifizierung

* **Benutzer-API**: *Profil → API-Tokens* (Recht `api.tokens`), Fähigkeit `read`, optional Ablaufdatum.
  Token handeln mit den Rechten und der Mandantenzuordnung des Benutzers.
  ```bash
  curl -H "Authorization: Bearer ogm_..." https://monitor.example.com/api/v1/firewalls
  ```
* **Collector-Protokoll**: eigene Tokens (`ogmc_acc_...`), nur für `/api/v1/collector/*`.

## Konventionen

* Paginierung: `?page=`, `?per_page=` (max. 200); Antwort `data`, `meta`, `links`.
* Zeitfilter: `from`, `to` (ISO 8601). Alle Zeiten UTC.
* Fehler: `{"error": {"code": "not_found", "message": "..."}}`; Codes u. a. `unauthenticated`,
  `forbidden`, `not_found`, `validation_failed`, `rate_limited`, `server_error`.
* Objekte anderer Mandanten → `404`.
* Rate Limits: 120/min je Benutzer, 600/min je Collector, 10/min Registrierungen je IP.
* Antworten enthalten nie Zugangsdaten.

## Endpunkte (v1)

| Methode | Pfad |
|---|---|
| GET | `customers`, `sites`, `firewalls`, `firewalls/{id}/status`, `firewalls/{id}/gateways`, `firewalls/{id}/default-gateways`, `firewalls/{id}/gateway-groups` |
| GET | `gateways/{id}/status`, `gateways/{id}/measurements`, `gateways/{id}/outages`, `gateways/{id}/statistics` |
| GET | `failover-events`, `events`, `collectors`, `collectors/{id}/status`, `system/summary`, `health` |
| POST | `collector/register`, `collector/heartbeat`, `collector/batches`, `collector/credentials/rotate` |
| GET | `collector/configuration`, `collector/batches/{id}` |

Versionierung: neue, inkompatible Versionen erhalten ein neues Präfix (`/api/v2`); `v1` bleibt bis zur
Abkündigung (Ankündigung im CHANGELOG) erhalten.

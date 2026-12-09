# OPNsense: API-Benutzer mit minimalen Rechten

Der Monitor nutzt **ausschließlich lesende** Endpunkte (Referenzversion OPNsense 26.7) und ändert nie
die Firewall-Konfiguration.

| Funktion | Methode | Endpunkt | Standardintervall |
|---|---|---|---|
| Gateway-Status | GET | `/api/routes/gateway/status` | 30 s |
| Routing-Tabelle | GET | `/api/diagnostics/interface/get_routes` | 30 s |
| Gateway-Log | POST (Suche) | `/api/diagnostics/log/core/gateways` | 60 s |
| System-Log | POST (Suche) | `/api/diagnostics/log/core/system` | 60 s |
| Gateway-Konfiguration | GET | `/api/routing/settings/search_gateway` | 15 min |
| Routing-Einstellungen | GET | `/api/routing/settings/get` | 15 min |
| Gateway-Gruppen | GET | `/api/routing/group_settings/search` | 15 min |

Die POST-Aufrufe der Logsuche sind reine Suchanfragen (`current`, `rowCount`, `sort`, `searchPhrase`).

## Benutzer anlegen

1. **System → Access → Groups**: Gruppe `api-gateway-monitor` anlegen.
2. Der Gruppe nur die Privilegien zuweisen, die die obigen Seiten/Endpunkte abdecken. In OPNsense 26.7
   heißen sie (Bezeichnungen können je Version leicht abweichen – im Dialog nach „Gateway“, „Routing“,
   „Log“ filtern):
   * *Status: Gateways* (Gateway-Status)
   * *Diagnostics: Routes* / Routing-Tabelle
   * *Diagnostics: Log Files* bzw. *System: Log Files* (Gateway- und System-Log)
   * *System: Gateways* (Gateway-Konfiguration, Routing-Einstellungen)
   * *System: Gateway Groups* (Gateway-Gruppen)
3. **System → Access → Users**: Benutzer `gateway-monitor` ohne Login-Shell, Mitglied nur dieser Gruppe,
   **kein** Admin. Unter *Effective Privileges* kontrollieren.
4. Beim Benutzer **API keys → +**: Key und Secret werden einmalig als Datei heruntergeladen.
5. In der WebGUI des Monitors unter *Firewalls → Bearbeiten → API-Zugriff* eintragen (nur Benutzer mit dem
   Recht `firewalls.credentials`; Speicherung verschlüsselt).
6. **Verbindungstest** ausführen: Die Capability-Matrix zeigt je Funktion `Unterstützt`, `Keine Berechtigung (403)`,
   `Nicht unterstützt (404)`, TLS-/Netzwerkfehler usw. Fehlende Privilegien sind an 403 zu erkennen.

> **Wichtig:** OPNsense kennt keine rein lesenden API-Scopes. Privilegien wie *System: Gateways*
> erlauben technisch auch Änderungen über die API. Der Monitor ruft nur die oben genannten lesenden
> Endpunkte auf; trotzdem gilt:
> * niemals ein Administratorkonto verwenden,
> * API-Zugriff per Firewall-Regel nur vom Server bzw. Collector erlauben,
> * Schlüssel regelmäßig erneuern (neuen Key anlegen, im Monitor eintragen, alten löschen).

## Firewall-Einrichtung

* WebGUI/API über HTTPS mit gültigem Zertifikat. Bei eigener CA das CA-Zertifikat (PEM) an der Firewall im
  Monitor hinterlegen. „Unsicheres TLS“ nur in Ausnahmefällen und nur je Firewall (Warnung in der UI).
* Erreichbarkeit: Direct Monitoring benötigt Zugriff von der Zentrale (z. B. über VPN), Collector Monitoring
  nur lokal vom Collector.
* Zeitzone der Firewall (System → Settings → General) im Monitor eintragen, wenn sie von der des Standorts
  abweicht – Logzeitstempel enthalten keinen Offset.
* Gateway-Monitoring (dpinger) aktiv lassen; ohne Monitoring-IP überwacht dpinger die Gateway-Adresse.
* Hinweis aus den Tests: die Endpunkte `/api/routes/gateway/get`, `getGatewayGroup` und
  `searchGatewayGroup` existieren in 26.7 nicht (404); `get_gateway`/`group_settings/get` ohne UUID liefern
  nur leere Vorlagen.

## Beobachtetes API-Verhalten (26.7, Testdaten unter `test-fixtures/opnsense/real-26.7`)

* `total_rows` ist bei vollen Seiten *Seitengröße·Seite + 1* und kein exakter Zähler.
* Seite 1 und 2 überlappen um genau eine Zeile; der Importer entfernt sie.
* `valid_from` wird ignoriert; Zeitfilterung erfolgt in der Anwendung.
* `rnum` ist relativ zur neuesten Zeile und daher keine stabile ID.
* `routing/settings/get` meldet `defaultgw: "1"` auch für Gateways, die `search_gateway` als
  `defaultgw: false` führt – maßgeblich ist `search_gateway`.

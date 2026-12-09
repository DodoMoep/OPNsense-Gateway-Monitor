# Zabbix

Die Zentrale selbst wird extern überwacht (sie kann ihren eigenen Ausfall nicht melden).

1. Template `integrations/zabbix/ogm_zabbix_template.yaml` importieren (Zabbix 7.0+:
   *Data collection → Templates → Import*).
2. Host anlegen (z. B. „OGM Zentrale“), Template *OPNsense Gateway Monitor by HTTP* verknüpfen.
3. Makros setzen:
   * `{$OGM.URL}` – z. B. `https://monitor.example.com`
   * `{$OGM.TOKEN}` – API-Token eines **Super-Administrators** mit Fähigkeit `read` (Typ *Secret text*).
     Andere Benutzer sehen nur ihre Mandanten und keine Serverinterna (`data.server` fehlt dann).
   * `{$OGM.POLL.AGE.MAX}` (Standard 300 s), `{$OGM.PENDING.MAX}` (Standard 100000)

## Items und Trigger

| Item | Trigger |
|---|---|
| `ogm.ready` – HTTP-Status von `/health/ready` | ≠ 200 (DISASTER), keine Daten 5 min (DISASTER) |
| `ogm.summary` – `/api/v1/system/summary` (Master) | keine Daten 10 min (HIGH) |
| Firewalls nicht erreichbar | > 0 (HIGH) |
| Gateways down / unbekannt | > 0 (AVERAGE / WARNING) |
| Aktive Failover-Episoden | > 0 (WARNING) |
| Konfigurationswarnungen | > 0 (INFO) |
| Collector offline | > 0 (HIGH) |
| Ausstehende Collector-Datensätze | > `{$OGM.PENDING.MAX}` (WARNING) |
| Scheduler läuft | = 0 (HIGH) |
| Fehlgeschlagene Jobs | > 0 (WARNING) |
| Alter des letzten Polls/Syncs | > `{$OGM.POLL.AGE.MAX}` (HIGH) |

Das Template wird mit `node scripts/dev/zabbix-template.mjs` erzeugt (stabile UUIDs).

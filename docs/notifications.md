# Benachrichtigungen, Berichte und Wartungsfenster

Zentral in der WebGUI unter **Benachrichtigungen** verwaltet. Änderungen wirken sofort, ein
Container-Neustart ist nicht nötig. Architektur und Entscheidungen: [ADR-0009](adr/0009-notification-system.md).

| Bereich | Inhalt |
|---|---|
| Übersicht | offene/behobene Störungen, Versandstatus der letzten 24 h, Profile mit Fehlern, nächste Berichte |
| Regeln | wer wann worüber benachrichtigt wird |
| Empfänger | Empfänger (ohne Benutzerkonto) und Empfängergruppen |
| Versandprofile | SMTP-Server, Microsoft-365-Tenants (Graph) und HTTP-Webhooks, Test |
| Vorlagen | Betreff/HTML/Text je Nachricht und Sprache, Vorschau, Versionen, Testversand |
| Berichte | geplante Monitoring-Berichte (HTML, PDF, CSV) |
| Versandprotokoll | jede Nachricht mit Versuchen, Status, Fehlern, erneutem Versand, CSV-Export |

## Versandprofile

Ein Profil beschreibt **wie** gesendet wird. Methoden:

| Methode | Zweck |
|---|---|
| SMTP | eigener oder kundenspezifischer Mailserver, internes Relay |
| Microsoft Graph | Versand über ein Microsoft-365-Postfach ohne SMTP ([notifications-graph.md](notifications-graph.md)) |
| Webhook | JSON an eine HTTP(S)-URL, optional HMAC-signiert |

* **Global** (ohne Kunde, nur Super-Administratoren) oder **kundenspezifisch**.
* **Standardprofil**: je Geltungsbereich eines. Auswahl beim Versand: Profil der Regel → Standardprofil
  des Kunden → globales Standardprofil.
* Beim Update auf 1.1 wird das globale Standardprofil *„Server mail settings (.env)“* angelegt; es nutzt
  die bisherigen `MAIL_*`-Einstellungen. Bestehende Installationen versenden ohne Neukonfiguration weiter.
* **Ersatzprofil** (optional): nur nach einem *eindeutigen* Fehler (z. B. Authentifizierung, HTTP 403,
  alle Versuche erschöpft), nie nach einem unklaren Versand. So entstehen keine Doppelzustellungen.
* **Ratenbegrenzung** je Profil (Nachrichten pro Minute, Standard 60).
* Zugangsdaten (SMTP-Passwort, Client-Secret, privater Schlüssel, Webhook-Secret) werden verschlüsselt
  (APP_KEY) gespeichert und nie wieder angezeigt. Leere Felder behalten den gespeicherten Wert.

### SMTP

| Feld | Hinweis |
|---|---|
| Server-Mail-Einstellungen verwenden | nutzt `MAIL_*` aus `.env` (wie bisher) |
| Host / Port | z. B. `smtp.example.com` / 587 |
| Verschlüsselung | **STARTTLS** (587, TLS wird erzwungen), **implizites TLS** (465) oder **keine** – nur für interne Relays, in der Liste mit Schloss-Symbol markiert |
| Benutzername / Passwort | leer = Relay ohne Authentifizierung |
| Zertifikatsprüfung | Standard an; eigenes CA-Zertifikat (PEM) möglich |
| Timeout, EHLO-Name | optional |
| Absender, Absendername, Reply-To | je Profil |

SSRF-Schutz: Der Host wird aufgelöst und gegen gesperrte Netze (Loopback, Link-Local/Cloud-Metadaten,
Multicast) geprüft. Die Verbindung geht an die geprüfte Adresse, das Zertifikat wird gegen den Hostnamen
geprüft. Private Netze (interne Relays) sind für **globale** Profile erlaubt
(`OGM_NOTIFY_GLOBAL_ALLOW_PRIVATE=true`), für **Kundenprofile** standardmäßig nicht
(`OGM_NOTIFY_CUSTOMER_ALLOW_PRIVATE=false`).

### Webhook

`POST` mit JSON:

```json
{"kind":"initial","subject":"[KRITISCH] RGT – …","text":"…","delivery_id":42,"incident_uuid":"…",
 "incident_status":"open","severity":"critical","customer":"…","site":"…","firewall":"RGT-FW01",
 "started_at":"2026-12-09T09:15:32Z","ended_at":null,
 "events":[{"uuid":"…","type":"gateway_down","severity":"critical","confidence":"confirmed",
            "occurred_at":"2026-12-09T09:15:32Z","summary":"…","gateway":"WAN1_DHCP","historical":false}],
 "default_route":"WAN2_LTE LTE","failover":{"detected":true,"previous_gateway":"…","current_gateway":"…"},
 "url":"https://monitor.example.com/notifications/incidents/…","test":false}
```

Mit Secret: `X-OGM-Timestamp` und `X-OGM-Signature: sha256=<hmac(secret, timestamp + "." + body)>`.
Keine Redirects; 2xx = angenommen, 429/5xx = erneuter Versuch (Retry-After wird beachtet), andere 4xx = Fehler.

## Empfänger und Gruppen

* Empfänger brauchen **kein Benutzerkonto**: Name, E-Mail, Kunde (oder global = intern), optional
  Standort, Sprache (de/en), Zeitzone, aktiv.
* Gruppen sind frei definierbar (z. B. interne IT, Kunden-IT, Geschäftsführung, Bereitschaft,
  Standortverantwortliche) und können in beliebig vielen Regeln und Berichten verwendet werden.
* In Regeln und Berichten werden Empfänger und Gruppen als **To**, **CC** oder **BCC** zugeordnet.
* **Mandantengrenzen**: Eine Nachricht über Kunde A geht nur an globale (interne) Empfänger und
  Empfänger von Kunde A – auch wenn eine Gruppe versehentlich andere enthält. Standortbezogene Empfänger
  erhalten nur Nachrichten ihres Standorts.
* Doppelte Adressen werden entfernt (To vor CC vor BCC). Empfänger verschiedener Sprachen erhalten
  getrennte Nachrichten in ihrer Sprache.

## Regeln

| Feld | Bedeutung |
|---|---|
| Geltungsbereich | global, Kunde, Standort, Firewall, Gateway, Gateway-Gruppe, Collector |
| Ereignistypen | leer = alle; Wiederherstellungen folgen ihrem Problemtyp |
| Mindestschweregrad | info / warnung / kritisch |
| Mindestdauer | Erstmeldung erst, wenn die Störung nach X s noch besteht |
| Korrelation / Fenster | zusammenhängende Ereignisse innerhalb des Fensters → eine Meldung (Standard 30 s, Einstellung *Korrelationsfenster*) |
| Kritisch sofort | kritische Ereignisse ohne Korrelationsfenster melden (Mindestdauer gilt weiter) |
| Wiederholung | erneute Meldung alle X Minuten, solange die Störung besteht |
| Eskalationsstufen | bis zu 3 Stufen: nach X Minuten (ab Störungsbeginn) einmalig an eigene Empfänger/Webhooks |
| Entwarnung | Abschlussmeldung, wenn eine Erstmeldung angenommen wurde |
| Zeitfenster | Wochentage und Uhrzeit (z. B. Mo–Fr 07–19 Uhr); außerhalb wird die Erstmeldung unterdrückt und nachgeholt, wenn die Störung beim Öffnen des Fensters noch besteht |
| Wartungsfenster beachten | Meldungen in Wartungsfenstern unterdrücken |
| Offline-Zusammenfassung | Rückblick nach Offline-Phasen (siehe unten) |
| Historische Ereignisse einzeln | standardmäßig aus |
| Versandprofil, Webhooks, Vorlagen-Set, Sprache | optional je Regel |

### Regelauflösung (keine Doppelmeldungen)

Regeln werden je Störung vom **spezifischsten** Geltungsbereich (Gateway → Gateway-Gruppe →
Firewall/Collector → Standort → Kunde) bis zu **globalen** Regeln ausgewertet. Eine Adresse, die eine
Nachricht (Erstmeldung, Update, Entwarnung …) einer Störung bereits über eine spezifischere Regel erhält,
wird aus weniger spezifischen Regeln entfernt. Im Versandprotokoll erscheint das als *unterdrückt –
durch spezifischere Regel abgedeckt*, mit den entfernten Adressen unter *Regelauflösung*.
Webhooks erhalten je Störung und Nachricht ebenfalls nur eine Zustellung, auch wenn mehrere Regeln sie nennen.

## Ereignisse

| Bereich | Ereignisse |
|---|---|
| Gateway | ausgefallen, wiederhergestellt, erhöhte Latenz, Paketverlust, eingeschränkte Verfügbarkeit, Monitoring deaktiviert |
| Routing | Default-Route geändert, Failover/Failback (bestätigt), mehrstufiges Failover, alle überwachten Gateways ausgefallen |
| Firewall | nicht erreichbar / wieder erreichbar, API-Authentifizierung, fehlende Berechtigungen, TLS-Fehler (als „nicht erreichbar“ mit Fehlerklasse), Konfigurationsänderungen und -warnungen |
| Collector | offline/online, Synchronisierung gestört, Puffer nahezu voll/voll, wenig Speicherplatz, veraltete Version, Konfiguration nicht angewendet |
| System | fehlgeschlagene Hintergrundaufträge (Importe, …), fehlgeschlagene geplante Aufgaben (Aggregation, Bereinigung, …), Datenlücken, Versandprobleme |

Systemereignisse haben keinen Kunden; sie werden nur über **globale** Regeln gemeldet. Ein
Versandproblem einer Meldung über ein Versandproblem erzeugt kein weiteres Ereignis (keine Schleife).

**Der vollständige Ausfall des zentralen Servers kann nicht von ihm selbst gemeldet werden.** Dafür die
Health-Endpunkte extern überwachen, z. B. mit Zabbix ([zabbix.md](zabbix.md)).

Schwellwerte für Collector-Meldungen: `config/ogm.php` → `collector_alerts` (Puffer 80 %/98 %, Speicher
< 1 GiB, Synchronisierung steht > 30 min, Konfiguration > 15 min nicht angewendet,
`OGM_COLLECTOR_MINIMUM_VERSION` für veraltete Versionen).

## Korrelation, Updates, Eskalation, Entwarnung

Ereignisse einer Firewall (bzw. eines Collectors) bilden eine **Störung**, solange eines ihrer Probleme
aktiv ist. Die Einzelereignisse bleiben unverändert in der Ereignishistorie.

Beispiel mehrstufige Störung:

1. 10:15:32 WAN1 fällt aus, 10:15:36 Failover auf WAN3 → **Erstmeldung** nach dem Korrelationsfenster:
   `[KRITISCH] RGT – WAN1_DHCP FRITZ!Box ausgefallen, Failover auf WAN3_PPPOE öffentliche IPv4`
2. 10:17:07 WAN3 fällt aus, 10:17:11 Failover auf WAN2 → **Statusaktualisierung**:
   `[UPDATE] RGT – Mehrere WAN-Ausfälle, Failover auf WAN2_LTE LTE`
3. nach 30 min weiterhin gestört → **Eskalation** an die Bereitschaft (falls konfiguriert)
4. 10:46 WAN3, 10:48:15 WAN1 wieder verfügbar, Failback → **Entwarnung**:
   `[ENTWARNUNG] RGT – Internetanbindungen wieder verfügbar` mit Beginn, Ende, Dauer
   („32 Minuten 43 Sekunden“), betroffenen Gateways, einzelnen Ausfallzeiten, Ersatzverbindung, Dauer der
   Ersatz-Default-Routen, aktueller Default-Route und erkanntem Failback.

Werte, die nicht zuverlässig ermittelbar sind, erscheinen als „unbekannt“. Eine umgeschaltete
Default-Route belegt nicht, dass Internetverkehr tatsächlich übertragen wird; die Meldung weist darauf hin.
Das Kürzel im Betreff (`RGT`) ist der Code des Standorts, sonst der Kundenname.

## Offline-Synchronisierung

Fällt die Internetanbindung eines Standorts vollständig aus, sieht die Zentrale zunächst nur, dass
Collector bzw. Firewall nicht erreichbar sind – die Ursache ist unbekannt. Nach der Wiederverbindung
überträgt der Collector seinen Puffer; die nachträglich verarbeiteten Ereignisse sind *historisch* und
lösen **keine Flut einzelner Meldungen** aus. Stattdessen entsteht ein **Rückblick**, sobald

* für die Wartezeit (*Offline-Rückblick: Wartezeit ohne neue Daten*, Standard 5 min) keine verspäteten
  Ereignisse mehr eingegangen sind **und**
* der Collector-Puffer leer ist – oder die maximale Wartezeit (Standard 30 min) abgelaufen ist; dann
  wird der Rückblick ausdrücklich als **unvollständig** gekennzeichnet.

Betreff: `[RÜCKBLICK] RGT – Ereignisse während der Offline-Phase`. Inhalt: Beginn/Ende/Dauer der
Offline-Phase, Chronologie (z. B. WAN1 down → Failover WAN3 → WAN3 down → Failover WAN2 → …), Anzahl
Ereignisse und Messwerte, Gateway-Ausfälle, Failover, nicht rekonstruierbare Datenlücken, aktueller
Gateway- und Synchronisierungsstatus. Regeln mit *Historische Ereignisse einzeln* erhalten zusätzlich
die Einzelmeldungen.

## Vorlagen

Für jede Nachricht (Erstmeldung, Update, Wiederholung, Eskalation, Entwarnung, Hinweis,
Offline-Rückblick, Bericht, Test) gibt es eingebaute Standardvorlagen auf Deutsch und Englisch
(HTML + Text, responsives Layout mit Kunden- und Anwendungslogo, Fußzeile, Links zur WebGUI).

* **Anpassen**: *Vorlagen → Vorlage bearbeiten* (Nachricht, Sprache, Kunde oder global, Vorlagen-Set).
  Der Editor ist mit der wirksamen Vorlage vorbelegt; die Vorschau zeigt Beispieldaten in einem
  abgeschotteten Rahmen.
* **Auswahl**: Kunde + Set der Regel → global + Set → Kunde + `default` → global + `default` → eingebaut.
* **Versionierung**: jede Speicherung ist eine Version; ältere Versionen lassen sich wiederherstellen.
  **Zurücksetzen** deaktiviert die Anpassung (die Standardvorlage gilt wieder). **Duplizieren** kopiert
  in ein anderes Set, eine andere Sprache oder zu einem Kunden.
* **Logos**: Kundenlogo auf der Kundenseite, Anwendungslogo und Fußzeile unter *Einstellungen*
  (PNG/JPEG, max. 512 KB; in E-Mails per Link ohne Token, in PDFs eingebettet).

### Vorlagensprache

Bewusst eingeschränkt – kein PHP, kein Blade, keine Funktionen, keine Shell:

```
{{customer.name}}                       Wert (im HTML automatisch maskiert)
{{#if failover.detected}} … {{else}} … {{/if}}
{{#unless incident.ended_at}} … {{/unless}}
{{#each events}}{{time}} {{type_label}} {{summary}}{{/each}}
```

Wichtige Platzhalter: `customer.name`, `site.name`, `scope_label`, `firewall.name`, `gateway.name`,
`gateway.status`, `gateway.latency`, `gateway.packet_loss`, `event.type`, `event.type_label`,
`event.severity`, `event.started_at`, `event.ended_at`, `event.duration`, `failover.previous_gateway`,
`failover.current_gateway`, `collector.name`, `collector.last_seen`, `dashboard.url`, `incident.url`,
`incident.headline`, `incident.started_at`, `incident.ended_at`, `incident.duration`, `subject_tag`,
`default_route.current`, Listen `events`, `gateways`, `replacement_routes`, `offline.*`, `report.*`.
Die vollständige Liste zeigt der Editor. Unbekannte Platzhalter bleiben leer und werden in der Vorschau
gemeldet. Aktive HTML-Inhalte (Skripte, Event-Handler, `javascript:`-Links, iframes) werden beim
Speichern entfernt; Betreffzeilen sind einzeilig (Schutz vor Header-Injection).

## Versandprotokoll

Jede Nachricht mit Kunde/Standort/Firewall, Störung, Regel, Profil, Methode, Empfängern, Betreff,
Erstellungs-/Versandzeit, Versuchen, Status, Fehler, HTTP-Code, Message-ID bzw. externer Request-ID
(Graph `request-id`) und der Versuchshistorie.

| Status | Bedeutung |
|---|---|
| Ausstehend / In Warteschlange / Wird gesendet | geplant bzw. in Bearbeitung |
| **Angenommen** | SMTP-Server bzw. Graph (HTTP 202) bzw. Webhook (2xx) hat angenommen – **keine** Zustellbestätigung |
| Neuer Versuch geplant | vorübergehender Fehler, Exponential Backoff (30 s, 2 min, 10 min, 30 min, 60 min; max. 6 Versuche) bzw. `Retry-After` |
| Fehlgeschlagen | dauerhafter Fehler oder Versuche erschöpft |
| **Zustellung unklar** | Verbindung brach ab, nachdem die Nachricht übertragen worden sein kann. **Kein automatischer Neuversand** (sonst drohen Duplikate); manuell möglich |
| Abgebrochen / Unterdrückt | Störung vorher behoben, Wartungsfenster, Zeitfenster, Kunde deaktiviert, durch spezifischere Regel abgedeckt … |

*Erneut senden* ist für fehlgeschlagene, unklare und abgebrochene Nachrichten möglich (Berechtigung
`notifications.resend`). Der vollständige Inhalt wird nur gespeichert, wenn *Nachrichteninhalte im
Versandprotokoll speichern* aktiv ist (Aufbewahrung einstellbar). Exactly-once-Zustellung kann kein
Mailsystem garantieren; das System verspricht sie nicht.

## Testbenachrichtigungen

* *Versandprofile → Test*: Testnachricht an die eigene Adresse oder einen konfigurierten Empfänger
  (Super-Administratoren: beliebige Adresse) oder nur Verbindungsprüfung (SMTP: Verbindung, TLS,
  Anmeldung; Graph: Token). Ergebnis mit Status, Antwortzeit, HTTP-Code, Request-ID und technischer
  Diagnose ohne Geheimnisse.
* *Vorlagen → Testnachricht senden*: aktuelle Vorlage (auch ungespeichert) mit synthetischen Beispieldaten.
* *Berichte → Jetzt erzeugen*: Bericht für die Vorperiode, als Test gekennzeichnet.
* Testnachrichten sind im Betreff/Fuß als Test gekennzeichnet und auf 20 je Benutzer und Stunde begrenzt.

## Hintergrundverarbeitung

* Queue `notifications` (Planung und Versand) und `reports` (Berichte) auf der vorhandenen Redis-/
  Worker-Infrastruktur; `polling` wird immer zuerst bearbeitet, Monitoring wird nicht blockiert.
* Der Zustand jeder Nachricht steht in der Datenbank; Jobs sind idempotent (Sperre beim Senden).
  Der Scheduler (`ogm:notifications`, minütlich) plant Updates, Wiederholungen, Eskalationen und
  Entwarnungen, erzeugt Rückblicke und fällige Berichte und **nimmt nach Neustarts verlorene Aufträge
  wieder auf**. Nachrichten, deren Versand durch einen Neustart unterbrochen wurde, werden als
  „Zustellung unklar“ markiert.

## Einstellungen

*Einstellungen*: Korrelationsfenster, Offline-Rückblick (Wartezeit, maximale Wartezeit), maximale
Versuche, Speichern der Nachrichteninhalte und Aufbewahrung, Aufbewahrung des Versandprotokolls und
der Berichtsdateien, Fußzeile, Anwendungslogo. Umgebungsvariablen: `OGM_NOTIFY_*`, `OGM_GRAPH_*` (siehe
`config/ogm.php`).

## Berechtigungen

| Berechtigung | Erlaubt |
|---|---|
| `notifications.view` / `notifications.manage` | Übersicht, Störungen, Regeln ansehen / bearbeiten |
| `notifications.test` / `notifications.resend` | Testnachrichten / erneuter Versand |
| `notification-logs.view` | Versandprotokoll |
| `mail-profiles.view` / `mail-profiles.manage` | Versandprofile |
| `recipients.view` / `recipients.manage` | Empfänger und Gruppen |
| `notification-templates.view` / `notification-templates.manage` | Vorlagen |
| `reports.view` / `reports.manage` / `reports.generate` | Berichte ansehen / planen / sofort erzeugen |

Globale Profile, Empfänger, Regeln, Vorlagen und Berichte verwalten nur Super-Administratoren;
Kundenadministratoren sehen und bearbeiten nur Objekte ihrer Kunden. Alle Änderungen stehen im Audit-Log.

## Wartungsfenster

Je Kunde/Standort/Firewall/Gateway mit Beginn/Ende:
* *Benachrichtigungen unterdrücken* – Nachrichten werden als „unterdrückt (Wartungsfenster)“
  protokolliert; bei Gateway-Fenstern nur, wenn alle betroffenen Gateways in Wartung sind.
* *Von SLA ausnehmen* – Zeit wird in der Verfügbarkeit separat ausgewiesen und (Einstellung) nicht gewertet.

Der Wartungsmodus einer Firewall (Firewall-Einstellungen) ist nur eine Kennzeichnung; die Erfassung läuft weiter.

## Fehlerbehebung

| Symptom | Ursache / Lösung |
|---|---|
| Keine Meldungen | Regel aktiv? Empfänger zugeordnet? Kunde *Benachrichtigungen* aktiv? Versandprotokoll prüfen (Grund bei „unterdrückt“) |
| „Kein Versandprofil verfügbar“ | globales Standardprofil fehlt oder ist deaktiviert |
| SMTP `535` | Benutzername/Passwort falsch → dauerhafter Fehler |
| SMTP Zertifikatsfehler | Host-Name passt nicht zum Zertifikat oder eigene CA fehlt |
| Graph `invalid_client` / `AADSTS7000215` | falsches oder abgelaufenes Client-Secret |
| Graph HTTP 403 `ErrorAccessDenied` | Mail.Send fehlt oder das Postfach liegt außerhalb des RBAC-Bereichs ([notifications-graph.md](notifications-graph.md)) |
| Graph HTTP 404 | Versandpostfach existiert nicht / falsch geschrieben |
| Graph HTTP 429 | Drosselung; automatisch nach `Retry-After` erneut |
| „Zustellung unklar“ | Empfang beim Empfänger prüfen, dann ggf. manuell erneut senden |
| Doppelte Meldungen | Regelauflösung im Versandprotokoll prüfen; verschiedene Sprachen ergeben getrennte Nachrichten |
| Keine Logos in E-Mails | Mailprogramme blockieren externe Bilder oft; `APP_URL` muss erreichbar sein |

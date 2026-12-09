# Benachrichtigungen und Wartungsfenster

## Kanäle

* **SMTP**: Empfängerliste; Versand über die SMTP-Einstellungen in `.env`.
* **HTTP-Webhook**: `POST` JSON an eine URL. Mit HMAC-Secret enthält jede Anfrage
  `X-OGM-Timestamp` und `X-OGM-Signature: sha256=<hmac(secret, timestamp + "." + body)>`.
  Ziele werden gegen SSRF geprüft (keine Loopback-, Link-Local-/Metadaten-Adressen, kein Redirect;
  private Netze nur mit `OGM_WEBHOOK_ALLOW_PRIVATE=true`).
* Erweiterbar: neue Kanaltypen in `App\Services\Notifications\ChannelSender`.
* Kanäle ohne Kunde („global“) und globale Regeln dürfen nur Super-Administratoren anlegen.

Webhook-Body (Beispiel):
```json
{"kind":"initial","subject":"[OGM] WAN1_DHCP: gateway_down …","text":"…","event_uuid":"…",
 "type":"gateway_down","severity":"critical","confidence":"confirmed","occurred_at":"2026-12-09T06:56:39Z",
 "customer":"…","site":"…","firewall":"…","gateway":"WAN1_DHCP","details":{…},"historical":false}
```

## Regeln

Geltungsbereich Kunde/Standort/Firewall/Gateway, Ereignistypen (leer = alle), Mindest-Schweregrad,
plus:

| Option | Verhalten |
|---|---|
| Mindestdauer | Versand erst, wenn der Zustand nach X s noch besteht (sonst „condition_resolved“) |
| Wiederholung | erneute Meldung alle X s, solange der Zustand besteht |
| Eskalation | nach X s zusätzlicher Kanal (einmalig) |
| Wiederherstellung | Meldung bei Recovery – nur wenn das Problem zuvor gemeldet wurde |
| Historische Ereignisse | standardmäßig **aus**: verspätet empfangene Ereignisse (Collector-Rückstau, Nachimport) lösen keine Alarmflut aus |
| Offline-Zusammenfassung | stattdessen eine Sammelmeldung je Firewall und Stunde |

Deduplizierung: je Regel, Kanal, Ereignis und Art genau eine Zustellung. Zustellversuche mit Backoff
(30 s … 15 min, 5 Versuche), Status in *Benachrichtigungen → Zustellungen*.

## Wartungsfenster

Je Kunde/Standort/Firewall/Gateway mit Beginn/Ende:
* *Benachrichtigungen unterdrücken* – Zustellungen werden als „suppressed (maintenance)“ protokolliert.
* *Von SLA ausnehmen* – Zeit wird in der Verfügbarkeit separat ausgewiesen und (Einstellung) nicht gewertet.

Der Wartungsmodus einer Firewall (Firewall-Einstellungen) ist nur eine Kennzeichnung; die Erfassung läuft weiter.

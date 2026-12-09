# Monitoring-Berichte

*Benachrichtigungen → Berichte → Neuer Bericht*.

| Feld | Bedeutung |
|---|---|
| Intervall | täglich, wöchentlich (Montag–Sonntag), monatlich, vierteljährlich, jährlich |
| Versandzeit / Zeitzone | Versand am ersten Tag der neuen Periode zur Versandzeit; der Bericht umfasst die **vorherige vollständige** Periode |
| Sprache | Deutsch oder Englisch |
| Geltungsbereich | alle Kunden (nur Super-Administratoren), Kunde, Standort, Firewall oder Gateway |
| Empfänger | Empfänger/Gruppen als To/CC/BCC (Mandantengrenzen wie bei Regeln) |
| Versandprofil, Vorlagen-Set | optional |
| Formate | HTML in der E-Mail (immer), optional **PDF** und **CSV** als Anhang |
| Kennzahlen | auswählbar (siehe unten) |

Beispielbetreff: `[MONATSBERICHT] RGT – Gateway-Verfügbarkeit November 2026`.

## Kennzahlen

* Anzahl Standorte, Firewalls, Gateways
* je Gateway: Verfügbarkeit, Anzahl Ausfälle, Gesamtausfallzeit, durchschnittliche und längste Ausfalldauer,
  mittlere Latenz und mittlerer Paketverlust, Datenabdeckung
* Failover-/Failback-Anzahl und Dauer der Ersatz-Default-Routen
* Erreichbarkeit der Firewalls und Collector
* Datenlücken (Anzahl, Dauer) und offene Konfigurationswarnungen
* chronologische Störungsübersicht

Verfügbarkeit nach [ADR-0008](adr/0008-availability.md): **unbekannte Zeiträume** zählen nie als
verfügbar und werden als Datenabdeckung ausgewiesen; **Wartungszeiten** werden separat angegeben und
(Einstellung *Wartungsfenster aus SLA ausnehmen*) nicht gewertet.

## Erzeugung

* Der Scheduler legt fällige Berichtsläufe an; die Erzeugung läuft auf der eigenen Queue `reports`
  und blockiert das Monitoring nicht. Jeder Lauf ist je Bericht und Periode eindeutig (kein Doppelversand
  nach Neustarts).
* PDF wird vollständig im Container mit Dompdf erzeugt (keine externen Abrufe; Logos eingebettet).
* CSV: Semikolon-getrennt, UTF-8 mit BOM, Zeiten in der Berichtszeitzone; Schutz gegen Formel-Injection.
* Dateien liegen unter `storage/app/private/reports/<lauf>/` (Volume `app_storage`) und werden nach
  *Aufbewahrung Berichtsdateien* (Standard 7 Tage) gelöscht. Kennzahlen bleiben im Berichtslauf erhalten.
* *Jetzt erzeugen*: Bericht der Vorperiode als **Test** (Download/HTML-Ansicht oder an einen
  Testempfänger) oder – mit `reports.manage` – sofort an alle Empfänger.
* Microsoft Graph überträgt Anhänge inline (max. ca. 3 MB); bei sehr großen Berichten PDF/CSV
  abwählen oder SMTP verwenden.

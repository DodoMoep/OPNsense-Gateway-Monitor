# Statistik und Aufbewahrung

## Kennzahlen (ADR-0008)

Für jeden Zeitraum (1 h, 24 h, 7/30/90 Tage, aktueller Monat/Jahr, benutzerdefiniert):

* **bekannte Zeit** = Zeit mit Statusmessungen (Segmente, Lücken > Stale-Schwelle zählen nicht) ∪ bestätigte Ausfallintervalle
* **Verfügbarkeit** = (bekannte Zeit − Ausfallzeit) / bekannte Zeit
* **Datenabdeckung** = bekannte Zeit / Zeitraum
* Ausfälle: Anzahl, Gesamtdauer, Mittelwert, Maximum (Ausfälle mit unbekanntem Beginn haben keine Dauer)
* Latenz Ø/max, Paketverlust Ø, Failover-/Failback-Anzahl, Dauer als Ersatz-Default-Route
* Firewall-Erreichbarkeit und deren Abdeckung

Beispiel: 99,95 % Verfügbarkeit bei 98,70 % Datenabdeckung bedeutet: In den 98,70 % bekannter Zeit war das
Gateway zu 99,95 % verfügbar; über die restlichen 1,30 % ist nichts bekannt (nicht „verfügbar“).

Wartungsfenster mit SLA-Ausschluss werden aus Zähler und Nenner entfernt
(`Einstellungen → Wartungsfenster aus SLA ausnehmen`). CSV-Export unter *Statistiken → CSV*
(Semikolon-getrennt, Formel-Injektion verhindert).

## Aggregation

Stündlich (Minute 5) werden die letzten 48 Stunden neu berechnet (verspätete Collector-Daten fließen ein),
daraus Tages- und Monatswerte. Lange Zeiträume nutzen Stundenaggregate plus Live-Berechnung der Ränder.

## Aufbewahrung (Standard, in *Einstellungen* änderbar)

| Daten | Dauer |
|---|---|
| hochauflösende Messwerte | 90 Tage (gelöscht nur, wenn eine Aggregation erfolgreich war) |
| Stundenwerte | 24 Monate |
| Tageswerte | 5 Jahre |
| Monatswerte | unbegrenzt |
| Rohlogs | 180 Tage (als Nachweis referenzierte Zeilen bleiben) |
| Ausfälle, Failover, Konfigurationsänderungen, Ereignisse | unbegrenzt |
| Heartbeats, API-Aufrufprotokoll | 30 Tage |

Löschung täglich 03:30 in Stapeln (`ogm:retention`).

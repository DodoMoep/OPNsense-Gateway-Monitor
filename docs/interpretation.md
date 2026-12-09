# Was bedeuten die angezeigten Zustände?

Der Monitor trennt bewusst zwischen dem, was OPNsense **meldet**, und dem, was daraus **abgeleitet** wird.

| Begriff | Quelle | Bestätigungsgrad | Bedeutung | Bedeutet **nicht** |
|---|---|---|---|---|
| Gateway-Ausfall | dpinger `ALERT … Alarm: x -> down` bzw. Statusmessung `down` | bestätigt (Log) / abgeleitet (Status) | Das Monitoring-Ziel des Gateways war nicht erreichbar | dass der Provider komplett ausgefallen ist (nur das Monitoring-Ziel) |
| Paketverlust / hohe Latenz | dpinger `loss`/`delay` | bestätigt | Grenzwerte (effektive Werte, siehe Gateway) überschritten | einen Ausfall |
| Default-Route-Wechsel | `ROUTING: setting inet default route to …` oder Routing-Tabelle | bestätigt (Log) / abgeleitet (Tabelle) | OPNsense hat eine andere Default-Route gesetzt | dass Verkehr erfolgreich darüber lief |
| Failover | Routenwechsel **und** Nachweis, dass das vorherige Gateway ausgefallen war (`ignoring down gateways`, Ausfall) | bestätigt / abgeleitet / Vermutung | automatische Umschaltung wegen Ausfall | eine manuelle Umstellung (diese bleibt „nicht klassifiziert“) |
| Failback | Rückkehr zum ursprünglichen Gateway der Episode | wie Failover | Ende der Failover-Episode | — |
| Episode | Folge von Wechseln vom Ursprungsgateway bis zur Rückkehr, z. B. WAN1 → WAN3 → WAN2 → WAN3 → WAN1 | schwächster Grad der Schritte | Dauer je Ersatzgateway | — |
| Abgeleitetes Gruppen-Failover | Gateway-Zustände + Trigger + Tiers einer Gateway-Gruppe | immer abgeleitet | voraussichtlich aktiver Tier | dass Policy-Based-Routing-Verkehr tatsächlich so floss |
| Firewall nicht erreichbar | Netzwerk-/TLS-/Timeout-Fehler der API | bestätigt | Zentrale bzw. Collector erreicht die API nicht | einen Gateway-Ausfall – Gateways werden „unbekannt“ |
| Collector offline | keine Heartbeats | abgeleitet | Zentrale hört nichts vom Collector | Strom- oder Internetausfall am Standort (nicht beweisbar) |
| Unbekannt / veraltet | keine aktuellen Messwerte | — | Zustand nicht bekannt | „verfügbar“ – unbekannte Zeit zählt nie als verfügbar |

`keeping inet default route …` ist **kein** Wechsel, sondern eine Bestätigung der bestehenden Route.

## Bestätigungsgrade (ADR-0005)

* **bestätigt** – direkt durch Logzeile/Statusmessung belegt
* **abgeleitet** – nach dokumentierten Regeln aus bestätigten Fakten berechnet
* **Vermutung** – heuristisch, z. B. Ursprungsgateway einer Episode ohne vorher bekannte Route
* **unbekannt** – nicht bestimmbar

Beginn eines Ausfalls, der schon vor Beginn der verfügbaren Logs bestand, wird **nicht erfunden**: er wird als „unbekannt“ (mit frühestmöglicher Untergrenze) angezeigt.

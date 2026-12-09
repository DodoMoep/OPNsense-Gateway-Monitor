# Erstkonfiguration

1. **Anmelden** mit dem über `ogm:install` angelegten Super-Administrator; im *Profil* 2FA aktivieren
   (TOTP-App, Schlüssel manuell eintragen, Wiederherstellungscodes sicher ablegen).
2. **Kunde** anlegen (*Kunden → Neuer Kunde*): Kundennummer, Zeitzone, Kontakt, Benachrichtigungen.
3. **Standort** anlegen: Kürzel, Zeitzone (leer = Kunde).
4. **Firewall** anlegen:
   * API-Basis-URL, API-Key/Secret ([opnsense-api.md](opnsense-api.md)), Zeitzone, Timeout
   * Modus *Direct Monitoring* oder *Collector Monitoring* (Collector vorher anlegen, [collector.md](collector.md))
   * Intervalle nur bei Bedarf überschreiben (Standard: Status/Routing 30 s, Logs 60 s, Konfiguration 15 min)
   * Speichern → im Direct-Modus startet automatisch der initiale Lognachimport (Standard 30 Tage).
5. **Verbindungstest** auf der Firewall-Seite (*Verbindungstest*) → Capability-Matrix prüfen.
6. Gateways erscheinen nach der ersten Konfigurationsabfrage (≤ 15 min, sofort nach Verbindungstest bzw.
   erster Statusabfrage). Je Gateway optional *Verbindungstyp* (Glasfaser, DSL, Kabel, LTE, 5G, Standleitung,
   Satellit, Sonstige) und *Anzeigename* setzen.
7. **Benutzer** anlegen (*Benutzer*): Rolle und Mandantenzuordnung (Kunde oder einzelne Standorte).

| Rolle | Rechte |
|---|---|
| Super-Administrator | alles inkl. Systemeinstellungen, globale Kanäle/Regeln |
| Administrator | zugewiesene Kunden: Standorte, Firewalls (inkl. Zugangsdaten), Collector, Benachrichtigungen, Benutzer (bis Operator) |
| Operator | Monitoring, Wartungsfenster, manuelle Syncs/Nachimporte, Warnungen bestätigen |
| Viewer | lesend auf zugewiesene Kunden/Standorte, Statistik-Export |
| Kunden-Viewer | lesend auf eigene Kundendaten |

8. **Benachrichtigungen** einrichten ([notifications.md](notifications.md)).
9. **Externe Überwachung** der Zentrale mit Zabbix ([zabbix.md](zabbix.md)).

Selbstregistrierung existiert nicht. Passwort-Reset per E-Mail (SMTP konfigurieren).

# Bekannte Einschränkungen

* **Verkehr wird nicht beobachtet.** Ausfälle, Routenwechsel und Gruppen-Tiers beschreiben, was OPNsense
  meldet bzw. was daraus abgeleitet wird – nicht, welchen Weg Pakete tatsächlich genommen haben.
* **OPNsense-Version** ist mit den minimalen Leserechten nicht zuverlässig ermittelbar und wird nicht geraten.
  Als getestet gilt nur die Referenzversion 26.7 (Fixtures).
* **Identische Logzeilen in derselben Sekunde** werden über eine Vorkommensnummer unterschieden. Ändert sich
  zwischen zwei Abfragen die Anzahl solcher Zeilen genau an einer Seitengrenze (z. B. durch Rotation),
  kann für diese eine Sekunde eine Zeile doppelt oder fehlend sein (ADR-0003).
* **Überlappung zwischen Logseiten** wird am Inhalt erkannt. Genau gleiche echte Zeilen an der Seitengrenze
  würden als Überlappung entfernt (in den realen Testdaten nicht vorgekommen).
* **Logrotation**: Wurden Logs rotiert, bevor sie gelesen wurden, ist der Zeitraum nicht rekonstruierbar
  und wird als Datenlücke angezeigt.
* **Sommerzeit**: Mehrdeutige Ortszeiten werden über die Reihenfolge der Logzeilen aufgelöst; bei einzelnen
  isolierten Zeilen in der doppelten Stunde kann die Zuordnung um 1 h abweichen (gekennzeichnet).
* **Minimale Rechte**: OPNsense bietet keine rein lesenden API-Scopes; die vergebenen Privilegien erlauben
  technisch auch Änderungen (der Monitor nutzt sie nicht).
* **Fehlende Heartbeats** beweisen weder Strom- noch Internetausfall am Standort.
* **Zustellung**: „Angenommen“ (SMTP-Antwort 250, Graph HTTP 202) ist keine Zustellbestätigung;
  Lese-/Zustellbestätigungen werden nicht ausgewertet. Exactly-once-Zustellung ist nicht möglich.
* **Microsoft Graph**: Anhänge nur inline (ca. 3 MB je Nachricht); Absendername wird von Exchange in der
  Regel durch den Anzeigenamen des Postfachs ersetzt.
* **Logos in E-Mails** werden per Link geladen und von vielen Mailprogrammen erst nach Freigabe angezeigt.
* **Ausfall des zentralen Servers** kann nicht vom Server selbst gemeldet werden (extern mit Zabbix überwachen).
* **Larastan** läuft auf Level 5; höhere Stufen sind offen (siehe `IMPLEMENTATION_STATUS.md`).
* **2FA-Einrichtung** ohne QR-Code (Schlüssel bzw. `otpauth://`-URI manuell übernehmen), da die CSP keine
  externen Bibliotheken zur QR-Erzeugung lädt.

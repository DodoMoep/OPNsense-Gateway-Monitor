# Sicherheit

## Grundsätze

* **Nur lesend** auf OPNsense; fester Endpunktkatalog, keine Schreib-Endpunkte im Code.
* **Zugangsdaten**: API-Key/Secret, 2FA-Secrets, Kanal-Konfigurationen mit `APP_KEY` (AES-256-CBC + HMAC,
  Laravel Encryption) verschlüsselt; nie in Logs, Exporten, API-Antworten oder Audit-Einträgen
  (Audit-Daten werden rekursiv bereinigt).
* **TLS**: Prüfung standardmäßig an; eigene CA je Firewall; unsicherer Modus nur mit zwei expliziten
  Schaltern je Firewall und sichtbarer Warnung.
* **Keine Credential-Weitergabe**: HTTP-Redirects werden weder vom Server noch vom Collector verfolgt.
* **SSRF-Schutz**: nur `http`/`https`, keine Benutzerinfos in URLs, DNS einmal aufgelöst und gepinnt
  (CURLOPT_RESOLVE), gesperrt: Loopback, Link-Local inkl. Cloud-Metadaten (169.254.169.254,
  `fd00:ec2::254`, 100.100.100.200), Multicast, `0.0.0.0/8`. Private Netze für Firewall-Ziele erlaubt
  (VPN), für Webhooks nur per `OGM_WEBHOOK_ALLOW_PRIVATE`. Nur Benutzer mit `firewalls.manage` bzw.
  `notifications.manage` dürfen Ziele setzen.
* **Mandantentrennung** in jeder Abfrage (Web, API, Exporte, Jobs); fremde Objekte → 404.
* **Web**: CSRF, sichere/HttpOnly/SameSite-Cookies, verschlüsselte Sessions, CSP ohne Inline-Skripte,
  `X-Frame-Options: DENY`, HSTS hinter HTTPS, Login-Rate-Limit (5 Versuche je E-Mail/IP), 2FA (TOTP),
  keine Selbstregistrierung, Passwort-Reset ohne Kontoaufzählung, deaktivierte Benutzer verlieren Sessions
  und Tokens.
* **API**: Sanctum-Tokens mit Fähigkeiten und optionalem Ablauf, Rate Limiting, einheitliche Fehler ohne
  Stacktraces.
* **Container**: Non-Root (www-data, nginx-unprivileged, distroless `nonroot`), `no-new-privileges`,
  alle Capabilities entfernt, read-only Root-FS für nginx und Collector, keine Secrets im Image,
  MariaDB/Redis nur im internen Netz.
* **Lieferkette**: Dependabot, `composer audit`, `npm audit`, `govulncheck`, Trivy-Scans, SBOM und
  Build-Provenance-Attestierung für alle Images.

## Schlüsselmanagement

| Schlüssel | Ort | Rotation |
|---|---|---|
| `APP_KEY` | `.env` oder Docker Secret `APP_KEY_FILE` | neuen Key setzen, alten in `APP_PREVIOUS_KEYS` (kommagetrennt) eintragen, damit vorhandene Daten lesbar bleiben; Zugangsdaten danach einmal neu speichern |
| OPNsense-API-Keys | verschlüsselt in der DB | an der Firewall neuen Key erzeugen, im Monitor eintragen, alten löschen |
| Collector-Tokens | nur SHA-256-Hash in der DB | *Zugangsdaten rotieren* (automatisch beim nächsten Heartbeat) oder *Widerrufen* |
| Collector-Datenschlüssel | Docker Secret (empfohlen) oder `/data/keys/data.key` | neuer Schlüssel erfordert Neu-Registrierung (lokaler Puffer vorher synchronisieren) |
| Registrierungstoken | einmalig, 24 h gültig | neues Token in der UI |

## Meldung von Schwachstellen

Siehe [`SECURITY.md`](../SECURITY.md).

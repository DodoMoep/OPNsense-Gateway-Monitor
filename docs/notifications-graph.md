# Versand über Microsoft 365 (Microsoft Graph)

Der Gateway Monitor versendet über `POST https://graph.microsoft.com/v1.0/users/{postfach}/sendMail`
mit **OAuth 2.0 Client Credentials** (Anwendungsberechtigung, keine interaktive Anmeldung). Geeignet
für Benutzer- und freigegebene Postfächer (Shared Mailbox). SMTP AUTH muss im Tenant nicht aktiviert sein.

## 1. Versandpostfach

Ein Postfach anlegen, z. B. die freigegebene Mailbox `monitoring@contoso.com` (keine Lizenz nötig).

## 2. App-Registrierung in Microsoft Entra ID

1. *Entra Admin Center → Identität → Anwendungen → App-Registrierungen → Neue Registrierung*:
   Name `OPNsense Gateway Monitor`, *Nur Konten in diesem Organisationsverzeichnis*, keine Umleitungs-URI.
2. Notieren: **Anwendungs-ID (Client-ID)** und **Verzeichnis-ID (Tenant-ID)**.
3. *Zertifikate & Geheimnisse*:
   * **Zertifikat (empfohlen)**: eigenes Zertifikat hochladen, z. B.
     ```bash
     openssl req -x509 -newkey rsa:3072 -sha256 -days 730 -nodes \
       -keyout ogm-graph.key -out ogm-graph.crt -subj "/CN=OPNsense Gateway Monitor"
     ```
     `ogm-graph.crt` in Entra hochladen; im Versandprofil Zertifikat (`.crt`) und privaten Schlüssel
     (`.key`) eintragen. Der Monitor meldet sich mit einer signierten Client-Assertion (RS256) an.
   * oder **Geheimer Clientschlüssel**: Wert sofort kopieren (wird später nicht mehr angezeigt), Ablaufdatum notieren.
4. **Nicht** in der App-Registrierung `Mail.Send` (Anwendung) mit Administratorzustimmung für den ganzen
   Tenant vergeben – das erlaubt Versand als **jedes** Postfach. Stattdessen Exchange Online Application
   RBAC verwenden (Schritt 3). Falls die Berechtigung bereits erteilt wurde, Zustimmung widerrufen.

## 3. Berechtigung auf das Versandpostfach beschränken (Exchange Online Application RBAC)

In der Exchange Online PowerShell (`Connect-ExchangeOnline`):

```powershell
# Service Principal der App in Exchange bekannt machen.
# Objekt-ID: Entra → Unternehmensanwendungen → "OPNsense Gateway Monitor" → Objekt-ID
# (nicht die Objekt-ID der App-Registrierung).
New-ServicePrincipal -AppId <Client-ID> -ObjectId <Objekt-ID des Service Principal> -DisplayName "OPNsense Gateway Monitor"

# Bereich: nur das/die Versandpostfach(er)
New-ManagementScope -Name "OGM Sender" -RecipientRestrictionFilter "PrimarySmtpAddress -eq 'monitoring@contoso.com'"

# Rolle "Application Mail.Send" nur für diesen Bereich
New-ManagementRoleAssignment -App <Client-ID> -Role "Application Mail.Send" -CustomResourceScope "OGM Sender"

# Prüfen (sollte True für das Versandpostfach, False für andere Postfächer liefern)
Test-ServicePrincipalAuthorization -Identity <Client-ID> -Resource monitoring@contoso.com
Test-ServicePrincipalAuthorization -Identity <Client-ID> -Resource ceo@contoso.com
```

Mehrere Postfächer: Filter z. B. auf eine Gruppe (`MemberOfGroup -eq '<DN>'`) oder eine
benutzerdefinierte Eigenschaft setzen. Änderungen können bis zu 30 Minuten (Cache) dauern.

Die ältere Methode *Application Access Policy* (`New-ApplicationAccessPolicy`) funktioniert ebenfalls,
wird von Microsoft aber durch RBAC for Applications ersetzt.

## 4. Versandprofil anlegen

*Benachrichtigungen → Versandprofile → Neues Profil*, Methode **Microsoft Graph**:

| Feld | Wert |
|---|---|
| Tenant-ID | Verzeichnis-ID oder `contoso.onmicrosoft.com` |
| Client-ID | Anwendungs-ID |
| Authentifizierung | Zertifikat (Zertifikat + privater Schlüssel) oder Clientgeheimnis |
| Versandpostfach | `monitoring@contoso.com` |
| Absendername | wird an Graph übergeben; Exchange zeigt meist den Anzeigenamen des Postfachs |
| Reply-To | optional |
| In „Gesendete Elemente“ speichern | Standard an |

Danach *Test → Nur Verbindung prüfen* (Token wird angefordert) und *Testnachricht senden*
(prüft zusätzlich Mail.Send und den RBAC-Bereich).

## Verhalten

* Tokens werden verschlüsselt zwischengespeichert und 5 Minuten vor Ablauf erneuert; nach HTTP 401
  einmalig neu angefordert.
* HTTP **202** = von Exchange angenommen – **keine** Zustellbestätigung.
* **429/503/504**: erneuter Versuch nach `Retry-After`; **5xx**: Backoff.
* **400/403/404**: dauerhafter Fehler (Graph-Fehlercode im Versandprotokoll), z. B. `ErrorAccessDenied`
  (Berechtigung/RBAC), `ErrorInvalidRecipients`, Postfach nicht gefunden.
* Anmeldefehler (`invalid_client`, `AADSTS…`) sind dauerhaft; Ursache steht im Protokoll, das Geheimnis nie.
* Anhänge werden inline übertragen (Graph-Grenze ca. 3 MB je Anfrage). Größere Berichte als Link/HTML
  versenden oder PDF/CSV deaktivieren.
* Verbindungsabbruch *nach* dem Absenden: „Zustellung unklar“, kein automatischer Neuversand.

## Sicherheit

* Clientgeheimnis bzw. privater Schlüssel werden mit `APP_KEY` verschlüsselt gespeichert und in der
  WebGUI nie angezeigt. Zertifikat statt Geheimnis verwenden und Laufzeiten überwachen.
* Für Kunden mit eigenem Microsoft-365-Tenant ein **kundenspezifisches** Profil anlegen; der Kunde
  erstellt die App-Registrierung in seinem Tenant und beschränkt sie per RBAC.
* Keine realen Microsoft-365-Zugangsdaten in Tests oder CI – die automatisierten Tests verwenden
  HTTP-Mocks (siehe [testing.md](testing.md)).

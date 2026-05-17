# Deployment auf Windows IIS mit PHP und ADFS

Diese Anleitung beschreibt das Deployment des Project-Monitoring-Dashboards
auf einem Windows Server mit IIS, PHP und ADFS-basierter Anmeldung
(SAML 2.0 via SimpleSAMLphp).

Die Node.js-Variante (`server/server.js`) wird dabei **nicht** mehr benoetigt.
Sie kann fuer Entwicklungszwecke parallel im Repository verbleiben.

## 1. Voraussetzungen

| Komponente            | Version            | Hinweis                                                         |
| --------------------- | ------------------ | --------------------------------------------------------------- |
| Windows Server        | 2019 / 2022        | mit IIS-Rolle aktiviert                                         |
| IIS                   | 10                 | Features: CGI, Static Content, URL Rewrite                      |
| URL Rewrite Module    | 2.1                | https://www.iis.net/downloads/microsoft/url-rewrite             |
| PHP fuer Windows      | 8.2 (Non-Thread-Safe) | https://windows.php.net/download/                            |
| Visual C++ Runtime    | passend zu PHP     | wird vom PHP-Installer angegeben                                |
| SimpleSAMLphp         | 2.x                | https://simplesamlphp.org/                                       |
| Composer (optional)   | aktuell            | nur falls SimpleSAMLphp via Composer installiert wird           |
| AD FS                 | Win2016+           | als SAML 2.0 IdP konfiguriert (siehe `ADFS-CONFIGURATION.md`)   |

## 2. Verzeichnisstruktur auf dem Server

Empfohlen:

```
C:\inetpub\dashboard\           <- IIS-Site-Root (Inhalt dieses Repos)
C:\inetpub\simplesamlphp\       <- SimpleSAMLphp-Installation
```

Der IIS-Application-Pool benoetigt Schreibrechte auf `C:\inetpub\dashboard\data`
und `C:\inetpub\dashboard\config` (fuer JSON-Persistenz und Backup-Rotation).

## 3. PHP via FastCGI in IIS einrichten

1. PHP nach `C:\Program Files\PHP\v8.2` entpacken (oder Installer benutzen).
2. `php.ini-production` zu `php.ini` kopieren, folgende Einstellungen pruefen:

   ```ini
   extension_dir = "ext"
   cgi.force_redirect = 0
   cgi.fix_pathinfo = 1
   fastcgi.impersonate = 1
   fastcgi.logging = 0
   date.timezone = "Europe/Berlin"
   session.save_path = "C:\inetpub\dashboard\data\sessions"
   session.cookie_httponly = 1
   session.cookie_secure = 1
   session.use_strict_mode = 1

   ; Module
   extension=mbstring
   extension=openssl
   extension=curl
   extension=xml
   extension=xmlreader
   extension=xmlwriter
   extension=intl
   extension=session
   extension=fileinfo
   ```

3. In IIS-Manager: *Handler Mappings* > *Add Module Mapping*
   - Request path: `*.php`
   - Module: `FastCgiModule`
   - Executable: `C:\Program Files\PHP\v8.2\php-cgi.exe`
   - Name: `PHP_via_FastCGI`
4. Im *FastCGI Settings* Dialog die `Activity Timeout` auf mindestens
   `30` Sekunden setzen (Long-Polling /api/events nutzt bis 15s).
5. PowerShell-Test:
   ```powershell
   "<?php phpinfo();" | Out-File -Encoding utf8 C:\inetpub\dashboard\phpinfo.php
   # http://localhost/phpinfo.php aufrufen, dann Datei wieder loeschen
   ```

## 4. Site anlegen und Repository deployen

1. IIS-Manager > *Sites* > *Add Website*
   - Site name: `project-monitoring`
   - Physical path: `C:\inetpub\dashboard`
   - Binding: `https` auf Port 443 (TLS-Zertifikat einbinden), zusaetzlich
     ggf. `http` -> Redirect auf https.
2. Inhalt dieses Repos in `C:\inetpub\dashboard` ablegen
   (Git, `robocopy`, oder MSDeploy).
3. Rechte fuer den App-Pool-Account setzen:
   ```powershell
   $appPool = "IIS AppPool\project-monitoring"
   icacls "C:\inetpub\dashboard\data"   /grant "$appPool:(OI)(CI)(M)" /T
   icacls "C:\inetpub\dashboard\config" /grant "$appPool:(OI)(CI)(M)" /T
   ```
4. `Anonymous Authentication` aktivieren, alle anderen IIS-Auth-Methoden
   deaktivieren. Die Anmeldung erfolgt vollstaendig ueber SimpleSAMLphp /ADFS.

## 5. SimpleSAMLphp installieren

Option A (manuell, empfohlen fuer kontrollierte Umgebung):

```powershell
# SimpleSAMLphp-Archiv von https://simplesamlphp.org/download/ herunterladen
Expand-Archive simplesamlphp-2.x.zip C:\inetpub\
Rename-Item C:\inetpub\simplesamlphp-2.x C:\inetpub\simplesamlphp
```

Option B (Composer im SAML-Verzeichnis):

```powershell
mkdir C:\inetpub\simplesamlphp
cd C:\inetpub\simplesamlphp
composer require simplesamlphp/simplesamlphp
```

### SimpleSAMLphp konfigurieren

`C:\inetpub\simplesamlphp\config\config.php`:

```php
'baseurlpath' => 'simplesaml/',
'auth.adminpassword' => 'BITTE_AENDERN',
'secretsalt'         => 'BITTE_LANGE_ZUFALLSKETTE',
'session.cookie.secure' => true,
'session.cookie.samesite' => 'None',
'enable.saml20-idp' => false,
'store.type'        => 'phpsession',
```

`C:\inetpub\simplesamlphp\config\authsources.php`:

```php
'default-sp' => [
    'saml:SP',
    'entityID' => 'https://dashboard.example.com/simplesaml/module.php/saml/sp/metadata.php/default-sp',
    'idp'      => 'http://adfs.example.com/adfs/services/trust',
    'discoURL' => null,
    'NameIDPolicy' => [
        'Format' => 'urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress',
        'AllowCreate' => true,
    ],
    'sign.authnrequest' => true,
    'redirect.sign'     => true,
    'redirect.validate' => true,
    'privatekey'        => 'sp.key',
    'certificate'       => 'sp.crt',
],
```

ADFS-IdP-Metadaten in `metadata/saml20-idp-remote.php` ablegen (von ADFS
exportierbar ueber `https://adfs.example.com/FederationMetadata/2007-06/FederationMetadata.xml`,
dann via *SimpleSAMLphp* -> *Federation* -> *XML to simpleSAMLphp metadata converter*
umwandeln).

### SimpleSAMLphp als Sub-Application veroeffentlichen

In IIS-Manager unter der Site `project-monitoring`:

1. *Add Application*
   - Alias: `simplesaml`
   - Physical path: `C:\inetpub\simplesamlphp\public`  (bei 2.x)
     oder `C:\inetpub\simplesamlphp\www` (bei 1.x)
2. `web.config` in `simplesaml/` anlegen:

   ```xml
   <?xml version="1.0" encoding="UTF-8"?>
   <configuration>
     <system.webServer>
       <defaultDocument>
         <files>
           <clear />
           <add value="index.php" />
         </files>
       </defaultDocument>
       <rewrite>
         <rules>
           <rule name="SimpleSAMLphp router" stopProcessing="true">
             <match url="^(.*)$" />
             <conditions logicalGrouping="MatchAll">
               <add input="{REQUEST_FILENAME}" matchType="IsFile" negate="true" />
               <add input="{REQUEST_FILENAME}" matchType="IsDirectory" negate="true" />
             </conditions>
             <action type="Rewrite" url="index.php/{R:1}" />
           </rule>
         </rules>
       </rewrite>
     </system.webServer>
   </configuration>
   ```

3. Testen: `https://dashboard.example.com/simplesaml/admin` muss die
   SimpleSAMLphp-Admin-Seite zeigen.

## 6. Dashboard mit SimpleSAMLphp verdrahten

1. Im Repo `config/saml.example.php` nach `config/saml.php` kopieren.
2. Werte anpassen:
   ```php
   'simplesamlphp_autoload' => 'C:\\inetpub\\simplesamlphp\\lib\\_autoload.php',
   'auth_source'            => 'default-sp',
   'admin_groups'           => ['DOMAIN\\IT-Project-Admins'],
   'user_groups'            => ['DOMAIN\\IT-Project-Users'],
   ```
3. `config/config.json` pruefen:
   - `allowedIps` so setzen, dass IIS-Clients zugelassen sind (oder leeres Array fuer "alle").
   - `security.requireLoginForChanges` = `true`.

## 7. Erststart und Smoke-Test

1. `https://dashboard.example.com/` aufrufen
   - Erwartung: index.html laedt, realtimeShim.js fragt `/api/auth-status` ab.
2. Klick auf *Login*  -> ADFS-Login-Seite, nach erfolgreicher Anmeldung
   Redirect zurueck auf Dashboard, Login-Button zeigt den Benutzernamen.
3. Neues Projekt anlegen, Schritt setzen.
   - Erwartung: andere Browser-Tabs sehen die Aenderung innerhalb von
     5 Sekunden (Polling) bzw. sofort wenn Long-Polling antwortet.
4. `https://dashboard.example.com/api/health` muss JSON `status: ok` liefern.
5. Logs:
   - IIS: `C:\inetpub\logs\LogFiles\W3SVC<n>\`
   - SimpleSAMLphp: `C:\inetpub\simplesamlphp\log\`
   - Dashboard: PHP error log (Pfad in `php.ini` setzen)

## 8. Wartung

- Backups der Projekt-Datei werden automatisch in `config/projects.json.backup-*`
  rotiert (zuletzt 10 Versionen).
- Das Event-Log fuer Polling liegt in `data/events.log` und wird automatisch
  auf 500 Eintraege gekuerzt.
- Sessions liegen in `data/sessions` (siehe `session.save_path`).
- Updates: einfach Dateien aktualisieren, IIS App-Pool *recyceln*
  (`Restart-WebAppPool project-monitoring`).

# ADFS-Konfiguration fuer das Project-Monitoring-Dashboard

Das Dashboard verwendet SAML 2.0 ueber SimpleSAMLphp gegen Active Directory
Federation Services (ADFS). Diese Anleitung beschreibt die noetigen
ADFS-seitigen Schritte.

> Annahme: SimpleSAMLphp ist bereits installiert und unter
> `https://dashboard.example.com/simplesaml/` erreichbar (siehe
> `IIS-SETUP.md`).

## 1. SP-Metadaten ermitteln

Nach erfolgreicher SimpleSAMLphp-Installation liefert die folgende URL die
Service-Provider-Metadaten des Dashboards:

```
https://dashboard.example.com/simplesaml/module.php/saml/sp/metadata.php/default-sp
```

Datei abspeichern (z. B. `sp-metadata.xml`).

## 2. Relying Party Trust in ADFS anlegen

ADFS-Management-Konsole oeffnen:

1. *Relying Party Trusts* > *Add Relying Party Trust ...*
2. *Claims aware* > *Start*
3. *Import data about the relying party from a file* > vorher gespeicherte
   `sp-metadata.xml` waehlen
4. Display name: `IT-Projekt-Monitoring`
5. Access control policy: *Permit specific group* (Empfehlung: Gruppe
   "IT-Project-Users" und "IT-Project-Admins")
6. Trust fertigstellen.

## 3. Claim Issuance Rules

Nach dem Anlegen die *Edit Claim Issuance Policy* oeffnen und folgende
Regeln erstellen:

### Regel 1 - LDAP-Attribute durchreichen

- Template: *Send LDAP Attributes as Claims*
- Attribute store: *Active Directory*
- Mapping:

  | LDAP Attribute             | Outgoing Claim Type                                                            |
  | -------------------------- | ------------------------------------------------------------------------------ |
  | User-Principal-Name        | `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/upn`                    |
  | E-Mail-Addresses           | `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress`           |
  | Display-Name               | `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/name`                   |
  | SAM-Account-Name           | `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/name`                   |

### Regel 2 - AD-Gruppen als Gruppenanspruch

- Template: *Send Group Membership as a Claim*
  oder fuer alle Gruppen:
- Template: *Send Claims Using a Custom Rule*

  ```
  c:[Type == "http://schemas.microsoft.com/ws/2008/06/identity/claims/windowsaccountname",
      Issuer == "AD AUTHORITY"]
    => issue(store = "Active Directory",
             types = ("http://schemas.xmlsoap.org/claims/Group"),
             query = ";tokenGroups;{0}", param = c.Value);
  ```

  Ergebnis: alle AD-Gruppen-DNs (oder Namen) werden im Claim
  `http://schemas.xmlsoap.org/claims/Group` ausgeliefert.

### Regel 3 (optional) - NameID

- Template: *Transform an Incoming Claim*
- Incoming claim type: `UPN`
- Outgoing claim type: `Name ID`
- Outgoing name ID format: `Email`

## 4. Signatur- und Verschluesselungseinstellungen

In den *Properties* des Trusts:

- *Signature*: Zertifikat aus `sp-metadata.xml` ist hinterlegt.
- *Encryption*: optional; wenn aktiviert, dann muss SimpleSAMLphp auch
  decrypten koennen (`privatekey` / `certificate` in authsources.php).
- *Advanced* > Secure hash algorithm: `SHA-256`.

## 5. Gruppenzuordnung im Dashboard

In `config/saml.php`:

```php
'admin_groups' => [
    'DOMAIN\\IT-Project-Admins',
    'CN=IT-Project-Admins,OU=Groups,DC=domain,DC=local',
],
'user_groups' => [
    'DOMAIN\\IT-Project-Users',
    'CN=IT-Project-Users,OU=Groups,DC=domain,DC=local',
],
```

Beide Varianten (Down-Level-Logon und Distinguished Name) duerfen
gleichzeitig stehen, der Vergleich erfolgt case-insensitive. Was ADFS
tatsaechlich liefert, sieht man am schnellsten via SimpleSAMLphp Debug:

```
https://dashboard.example.com/simplesaml/module.php/admin/test/default-sp
```

Dort die Attribute-Tabelle pruefen.

## 6. Troubleshooting

| Symptom                                       | Vermutung                                          |
| --------------------------------------------- | -------------------------------------------------- |
| Browser landet immer wieder bei ADFS-Login    | Cookies nicht persistent (HTTPS fehlt, SameSite)   |
| `urn:oasis:names:tc:SAML:2.0:status:Requester`| ACS-URL im RPT stimmt nicht mit SP-Metadaten ueberein |
| 403 nach Login im Dashboard                   | Gruppe nicht in `admin_groups`/`user_groups`       |
| Login klappt, aber keine Rollen               | Claim-Regel fuer Gruppen liefert leere Werte       |
| `MSIS7012` / SignatureVerificationFailed      | SP-Zertifikat im RPT veraltet                      |

## 7. Rollover des SP-Zertifikats

1. Neues SP-Zertifikat in `C:\inetpub\simplesamlphp\cert\` ablegen
   (`sp.crt` + `sp.key`).
2. SimpleSAMLphp neu starten / App-Pool recyceln.
3. In ADFS *Properties* > *Signature* > *Add* das neue Zertifikat hinzufuegen,
   alt + neu zusammen aktiv halten bis Cutover abgeschlossen.
4. Altes Zertifikat in ADFS entfernen.

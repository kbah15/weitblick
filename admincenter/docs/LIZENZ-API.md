# Lizenz-API des WEITBLICK Admincenters

So prüfen WEITBLICK-Produkte (SafetyHub, ELINA, LOGIG-PRO, JARVIS, Ticketcenter …) ihre Lizenz. A.R.I.S. ist ausgenommen.

## Grundidee

- Im Admincenter wird ein **Lizenzpaket** angelegt: Kunde + Produkt + Anzahl Lizenzen (1, 5, 10, 25 oder frei) + Laufzeit.
- Jede **Lizenz** ist ein Schlüssel `WB-XXXXX-XXXXX-XXXXX-XXXXX`, der **an genau eine E-Mail-Adresse** gebunden ist.
- Das Produkt schickt E-Mail + Schlüssel + seine Installations-ID an das Admincenter und bekommt eine **signierte Bescheinigung** (Ed25519) zurück.
- Die Bescheinigung gilt 7 Tage (`token_ttl_hours`), höchstens bis zum Lizenzende. Danach fragt das Produkt neu.
- Ist das Admincenter nicht erreichbar, gilt die letzte Bescheinigung noch `grace_days` (Standard 7) weiter.
- Je Lizenz dürfen höchstens `max_activations` Installationen/Geräte aktiv sein (im Paket einstellbar, Standard 3).

## Adresse

Standard (läuft auf jedem Webhosting): `https://<domain>/admincenter/public/index.php?r=/api/v1/license/validate`
Mit `'pretty_urls' => true`: `https://<domain>/api/v1/license/validate`

Im PHP-Client ist die Basisadresse daher z. B. `https://<domain>/admincenter/public/index.php?r=` – der Client hängt `/api/v1/...` an.

## `POST /api/v1/license/validate`

Anfrage (JSON):

```json
{
  "product": "SAFETYHUB",
  "email": "anna@icc.at",
  "license_key": "WB-7KQ2P-…",
  "installation_id": "3f1c…",
  "label": "safetyhub.icc.at"
}
```

| Feld | Pflicht | Bedeutung |
| --- | --- | --- |
| `product` | ja | Produktcode aus Admincenter → Produkte |
| `email` | ja | E-Mail-Adresse, an die der Schlüssel gebunden ist |
| `license_key` | ja | Schlüssel; Groß-/Kleinschreibung, Leerzeichen und Bindestriche egal |
| `installation_id` | ja | stabile ID der Installation (max. 100 Zeichen) |
| `label` | nein | Anzeigename der Installation im Admincenter |
| `version` | nein | installierte Version (ab 1.8.0), z. B. `1.3.0` – erscheint unter Updates |

Antwort **200** bei gültiger Lizenz:

```json
{
  "valid": true,
  "reason": "ok",
  "message": "Lizenz gültig",
  "token": "<payload>.<signatur>",
  "expires_at": "2026-12-01T20:27:06+00:00",
  "license": { "license_id": 1, "product": "SAFETYHUB", "email": "anna@icc.at", "edition": "STANDARD", "customer": "ICC Fassadentechnik", "valid_until": "2027-12-31" }
}
```

Antwort **403** bei ungültiger Lizenz: `{"valid": false, "reason": "...", "message": "..."}`

| `reason` | Bedeutung |
| --- | --- |
| `invalid_request` | Feld fehlt |
| `invalid_key` | Schlüssel unbekannt (auch: neu ausgestellt oder übertragen) |
| `email_mismatch` | Schlüssel gehört zu einer anderen E-Mail |
| `wrong_product` | Schlüssel gilt für ein anderes Produkt |
| `license_suspended` / `license_revoked` | Lizenz gesperrt / widerrufen |
| `package_suspended` | ganzes Paket gesperrt |
| `not_yet_valid` / `expired` | außerhalb der Laufzeit |
| `activation_limit` | zu viele Installationen für diese Lizenz |

Antwort **429** `rate_limited`: mehr als 30 Fehlversuche (falscher Schlüssel/E-Mail) in 15 Minuten von derselben IP.

## Bescheinigung (Token) prüfen

`token` = `base64url(JSON) . "." . base64url(Ed25519-Signatur über den ersten Teil)`.

Inhalt: `license_id, product, email, edition, customer, valid_until, v, installation_id, iat, exp, grace_days`.

**Ab 1.6.0 – Module und Benutzeranzahl:** Hat das Produkt einen Modulkatalog (Produkte → Module, z. B. SafetyHub), stehen zusätzlich in Antwort (`license`) und Bescheinigung:

| Feld | Bedeutung |
| --- | --- |
| `modules` | Liste der freigeschalteten Modulcodes, z. B. `["ARBEITSMITTEL","UNTERWEISUNG"]`; leer = nur Basis |
| `max_users` | erlaubte aktive Benutzerkonten je Installation, `null` = unbegrenzt |

`v` ist dann `2`. Produkte ohne Modulkatalog bekommen beide Felder nicht (wie bis 1.5.0, `v` = 1).
Module und Benutzerzahl lassen sich im Paket ändern, **ohne neuen Schlüssel**; das Produkt bekommt die Änderung bei der nächsten Online-Prüfung (SafetyHub fragt einmal täglich).

Modulkatalog SafetyHub (Migration `008_module.sql`): `ARBEITSMITTEL`, `UNTERWEISUNG`, `MONTEURE`, `BAU`, `UNFAELLE`, `NACHWEISE`, `SVP`, `KI`. Die Codes müssen mit `app/lib/modules.php` in SafetyHub übereinstimmen.

Das Produkt prüft mit dem **öffentlichen Schlüssel** (Admincenter → System & Update, oder `GET /api/v1/public-key`):

1. Signatur gültig?
2. `product` = eigener Produktcode, `installation_id` = eigene ID?
3. `exp` in der Zukunft? Sonst neu online prüfen; bei Nichterreichbarkeit bis `exp + grace_days` weiterlaufen.

Updates an Installationen ausliefern: siehe [UPDATES.md](UPDATES.md).

Fertiger Client für PHP: [`clients/php/WeitblickLicense.php`](../clients/php/WeitblickLicense.php).

## Regeln für die Einbindung (aus WBL-LIC-001)

- Lizenzprüfung serverseitig beim Login und vor geschützten Aktionen, nicht nur im Menü.
- Kein Bypass per URL, API oder Hintergrundprozess.
- Datenexport und gesetzlich nötige Nachweise bleiben auch ohne gültige Lizenz erreichbar.
- Keine echten Schlüssel ins Repository.

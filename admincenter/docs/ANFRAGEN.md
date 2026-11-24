# Anfragen (ab 1.2.0)

Anfragen kommen auf drei Wegen ins Admincenter: Website-Formular, E-Mail-Postfach und manuelle Erfassung.
Alle Einstellungen stehen unter **Anfragen → Einstellungen** (nur Administratoren).

## Website-Formular

Das Formular schickt per `POST` an

```
https://<domain>/admincenter/public/index.php?r=/api/v1/anfrage
```

| Feld        | Pflicht | Inhalt                                                         |
|-------------|---------|----------------------------------------------------------------|
| `form_key`  | ja      | Formular-Schlüssel aus den Einstellungen                       |
| `email`     | ja      | E-Mail-Adresse des Absenders                                   |
| `message`   | ja      | Nachricht                                                      |
| `name`      |         | Name                                                           |
| `company`   |         | Unternehmen                                                    |
| `phone`     |         | Telefon                                                        |
| `subject`   |         | Betreff (sonst die erste Zeile der Nachricht)                  |
| `product`   |         | Produktcode, z. B. `SAFETYHUB`                                 |
| `page`      |         | Seite, von der die Anfrage kommt                               |
| `website`   |         | Spam-Falle: unsichtbar lassen. Ist es ausgefüllt, wird nichts gespeichert |

Antwort:
- normales HTML-Formular: Weiterleitung auf die Danke-Seite (oder eine einfache Bestätigungsseite);
- mit `Accept: application/json` oder JSON-Inhalt: `{"ok": true}` bzw. `{"ok": false, "error": "…"}` mit Status 403, 422 oder 429.

Für den Versand per JavaScript (`fetch`) muss die Website unter „Erlaubte Websites“ stehen (CORS).
Je Absender-IP gehen höchstens 5 Anfragen in 10 Minuten durch.

## E-Mail-Postfach

Das Admincenter meldet sich per IMAP am Postfach an, liest **ungelesene** Mails, legt daraus Anfragen an und markiert sie als gelesen. Es wird nichts gelöscht oder verschoben.

- Betreff enthält eine Anfragenummer wie `[A-2026-0007]` → die Mail wird an diese Anfrage angehängt und die Anfrage springt auf „Neu“.
- Mails, die das Admincenter selbst verschickt hat, Unzustellbarkeitsmeldungen und schon übernommene Mails (gleiche Message-ID) werden übersprungen.
- Auf Abwesenheitsnotizen und Newsletter geht keine Eingangsbestätigung zurück.
- Antworten aus dem Admincenter tragen das Postfach als Antwortadresse, damit die Rückmeldung des Kunden wieder zugeordnet wird.

Abruf:
1. beim Öffnen von Cockpit oder Anfragen, höchstens alle 5 Minuten;
2. Knopf „Postfach abrufen“;
3. Cronjob auf die Adresse aus den Einstellungen (`…?r=/api/v1/cron/anfragen&token=…`), z. B. alle 10 Minuten.

World4You: Server `imap.world4you.com`, Port 993, SSL/TLS, Benutzer = volle E-Mail-Adresse.
Das Passwort wird mit einem Schlüssel aus `config.php` verschlüsselt gespeichert.

## E-Mails

Vorlagen im E-Mail-Designer:
- **Anfrage: Benachrichtigung ans Team** – an die Adressen aus den Einstellungen (leer = alle Administratoren); „Antworten“ im Mailprogramm geht direkt an den Kunden.
- **Anfrage: Eingangsbestätigung** – an den Absender (abschaltbar, nie bei manueller Erfassung).
- **Anfrage: Antwort** – Rahmen um den Text, der in der Anfrage geschrieben wird.

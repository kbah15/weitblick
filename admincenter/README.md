# WEITBLICK Admincenter

Zentrale Steuerplattform von WEITBLICK. Version **1.8.0**: Kern, Kunden, Produkte, **Lizenzvergabe** für alle WEITBLICK-Software, **E-Mail-Designer**, **Anfragen**, **Kalender**, **Angebote & Aufträge**, **JARVIS**, **Tickets** und **Updates** für alle installierten Produkte.

Dokumentation und Versionsplan in Notion: „WEITBLICK Admincenter – Dokumentation“ und „Admincenter – Versionen & Änderungsprotokoll“ (Projekt PRJ-069).

## Was das Admincenter kann

- **Lizenzpakete** je Produkt und Kunde: 1, 5, 10, 25 oder beliebig viele Lizenzen, Edition, Laufzeit, Geräte je Lizenz.
- **Jeder Schlüssel ist an eine E-Mail gebunden** (`WB-XXXXX-XXXXX-XXXXX-XXXXX`). Gespeichert wird nur ein Hash, der Klartext wird einmal angezeigt und per E-Mail versendet.
- Lizenz sperren, entsperren, widerrufen, neu ausstellen, auf andere E-Mail übertragen, Paket aufstocken/verlängern, Geräte entfernen.
- **Lizenz-API** für die Produkte mit Ed25519-signierter Bescheinigung und Kulanzfrist bei Offline-Betrieb → [docs/LIZENZ-API.md](docs/LIZENZ-API.md), fertiger PHP-Client in [clients/php](clients/php/WeitblickLicense.php).
- Cockpit (ablaufende Pakete, unversendete Lizenzen, letzte Vorgänge), Kunden, Produkte, Protokoll, Benutzer mit Rollen, Zwei-Faktor-Anmeldung (TOTP), System & Update.
- **E-Mail-Designer:** Logo, Farben, Absender und Fußzeile für alle Mails; Vorlagen je Anlass mit Platzhaltern, Vorschau und Testversand.
- **Anfragen:** Eingang aus dem Website-Formular, aus einem E-Mail-Postfach (IMAP) und manuell erfasst. Benachrichtigung ans Team, Eingangsbestätigung, Status, Zuständigkeit, Notizen, Antwort direkt aus dem Admincenter, Kunde aus Anfrage anlegen → [docs/ANFRAGEN.md](docs/ANFRAGEN.md).
- **Kalender:** eigene Termine (auch zu Anfragen und Kunden), Wochen- und Monatsansicht, Outlook/Microsoft 365 und Google Kalender per ICS-Abo eingebunden, Admincenter-Termine als Abo für Outlook, Google und Handy, Termine von heute und morgen im Cockpit → [docs/KALENDER.md](docs/KALENDER.md).
- **Preisliste für Lizenzen:** Staffelpreise je Produkt, Edition und Abrechnung plus Einrichtungsgebühr, werden im Angebot automatisch eingesetzt.
- **Angebote & Aufträge:** Angebot aus Anfrage oder für einen Kunden mit Positionen, Mengen, Rabatt und Umsatzsteuer (auch Kleinunternehmer), PDF mit Logo und Firmendaten, Versand per E-Mail mit PDF und Link, Online-Annahme durch den Kunden, daraus automatisch ein Auftrag mit Status und Fälligkeit. Rechnungen bleiben im bestehenden Programm → [docs/ANGEBOTE.md](docs/ANGEBOTE.md).
- **JARVIS:** Tagesbriefing aus den echten Daten (im Cockpit, auf der JARVIS-Seite und jeden Morgen per E-Mail), Suche über Kunden, Anfragen, Angebote, Aufträge und Lizenzen, Schnittstelle für den eigenen JARVIS-Dienst: er liest das Briefing und legt Antwortentwürfe und Notizen als Vorschläge ab, die erst nach Freigabe übernommen werden → [docs/JARVIS.md](docs/JARVIS.md).
- **Tickets:** zentrale Anlaufstelle für Tickets aus allen Systemen (ELINA, JARVIS, SafetyHub, Website …). Jedes System meldet über die Schnittstelle mit eigenem Schlüssel; Liste mit Filter nach System und Priorität, Zuweisung, Status, interne Notizen, Antworten (für das System sichtbar und per E-Mail), im Cockpit und im JARVIS-Briefing → [docs/TICKETS.md](docs/TICKETS.md), PHP-Client in [clients/php](clients/php/WeitblickTickets.php).
- **Updates:** neue Versionen der Produkte hochladen, bei allen Installationen ankündigen (im Produkt und per E-Mail), freigeben – sofort, zu einem Zeitpunkt oder schrittweise in Prozent – und sehen, welche Installation auf welcher Version läuft. Signierte Pakete, Sicherung und automatische Rücknahme bei Fehlern → [docs/UPDATES.md](docs/UPDATES.md), PHP-Client in [clients/php](clients/php/WeitblickUpdate.php).
- **Modular:** neues Modul = Klasse unter `app/Modules/<Name>/` + Eintrag in `app/modules.php` + SQL-Datei in `migrations/`. Neue Mail-Anlässe trägt ein Modul in `app/Mail/MailTemplates.php` ein.

## Voraussetzungen

PHP 8.1+ mit `pdo_mysql`, `sodium`, `mbstring`; MySQL 5.7+/MariaDB 10.3+; Apache mit `mod_rewrite` (World4You passt).

## Installation (World4You)

1. Ordner `admincenter/` per FTP in den Webspace hochladen, z. B. nach `/admincenter`.
2. `https://deine-domain.at/admincenter/` öffnen. Es leitet auf `…/admincenter/public/index.php` weiter. Ohne `config/config.php` zeigt es frisch erzeugte Werte für `setup_token`, `key_pepper` und `signing_secret` an.
3. `config/config.sample.php` nach `config/config.php` kopieren, Datenbank `5352684db33` mit Benutzer/Passwort eintragen und die Werte aus Schritt 2 übernehmen. `base_path` leer lassen. **`key_pepper` und `signing_secret` nie mehr ändern und mit sichern** – sonst werden alle Schlüssel ungültig.
4. Seite neu laden → Einrichtung: `setup_token` eingeben, ersten Administrator anlegen.
5. Anmelden, unter „Mein Konto“ die Zwei-Faktor-Anmeldung einschalten.
6. Unter „System & Update“ den öffentlichen Lizenz-Schlüssel kopieren – den brauchen die Produkte.

Adressen sehen standardmäßig so aus: `…/public/index.php?r=/lizenzen`. Das läuft ohne mod_rewrite. Wer eine eigene Subdomain mit Document Root auf `public/` und funktionierendes mod_rewrite hat, kann `'pretty_urls' => true` setzen und bekommt `…/lizenzen`.

## Update

Datenbank sichern → alle Dateien außer `config/config.php` und `storage/` ersetzen → Admincenter aufrufen. Neue Tabellen legt es beim ersten Aufruf selbst an. Versionsregeln wie bei SafetyHub und ELINA (Korrektur / Neue Funktion / Hauptversion), siehe [CHANGELOG.md](CHANGELOG.md).

## Tests

Brauchen eine leere MySQL/MariaDB-Testdatenbank (alle Tabellen darin werden gelöscht):

```
AC_TEST_DSN="mysql:host=127.0.0.1;dbname=ac_test;charset=utf8mb4" AC_TEST_USER=ac AC_TEST_PASS=ac php tests/run.php
```

## Aufbau

```
public/          Webroot: index.php (alle Seiten + API), assets/
app/Core/        Datenbank, Anmeldung, Sitzung, CSRF, TOTP, Protokoll, Router, Modul-System
app/Licensing/   Lizenzlogik: Schlüssel, Signatur, LicenseService
app/Inquiries/   Anfragen: InquiryService, Postfach-Abruf (IMAP ohne PHP-Erweiterung), MIME-Leser
app/Calendar/    Kalender: CalendarService, ICS-Leser mit Serienterminen
app/Jarvis/      JARVIS: Briefing, Vorschläge, Suche, Schnittstelle für den JARVIS-Dienst
app/Tickets/     Tickets: TicketService, Schnittstelle für die Systeme (Schlüssel je System)
app/Sales/       Angebote & Aufträge: SalesService, Preisliste, Angebots-PDF, Online-Angebot, Firmendaten
app/Pdf/         Kleiner PDF-Schreiber ohne Fremdbibliothek
app/Mail/        E-Mail-Designer: Gestaltung, Vorlagen, HTML-Mail
app/Modules/     Cockpit, JARVIS, Anfragen, Kalender, Angebote & Aufträge, Kunden, Lizenzen, Produkte, E-Mail-Designer, System
app/Views/       HTML-Vorlagen
migrations/      SQL-Dateien, laufen der Reihe nach genau einmal
clients/php/     Lizenz-Client zum Einbinden in PHP-Produkte
```

A.R.I.S. (PRJ-007) ist von der Lizenzvergabe ausgenommen.

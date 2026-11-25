# Änderungsprotokoll – WEITBLICK Admincenter

Versionsregeln: HAUPT.NEBEN.KORREKTUR wie bei SafetyHub und ELINA. Neuester Eintrag oben.

## 1.8.0 – 25.11.2026 · Neue Funktion: Updates an alle Installationen

**Neu**
- Menüpunkt **Updates**: neue Versionen der Produkte hochladen (oder per FTP in den Eingang legen), mit Titel, „Was ist neu?“, Art und Dringlichkeit.
- **Ankündigen → Freigeben → Zurückziehen.** Jede installierte Version fragt regelmäßig nach, zeigt die Ankündigung („Update 1.4.0 kommt am …“) und bekommt nach der Freigabe das Update angeboten. Mit „Verfügbar ab“ wird zu einem festen Zeitpunkt von selbst freigegeben.
- **Ausspielen an alle oder schrittweise:** Verteilung in Prozent, Mindestversion (ältere Installationen gehen über einen Zwischenschritt), Testversionen `-test.N` nur an Pakete mit Edition TEST/INTERN, „automatisch installieren erlaubt“.
- **Ankündigung per E-Mail** an alle aktiven Lizenznehmer des Produkts. Neue Vorlage „Update: Ankündigung an Lizenznehmer“ im E-Mail-Designer.
- **Überblick:** je Produkt, wie viele Installationen auf welcher Version laufen; je Update jede Installation mit Kunde, Version und Stand (Angeboten, Heruntergeladen, Installiert, Fehlgeschlagen mit Meldung).
- **Schnittstelle** `/api/v1/updates/{check,download,report}`, angemeldet mit der Lizenzbescheinigung. Jedes Update hat ein signiertes Manifest (SHA-256), die Dateien liegen nicht öffentlich. Gesperrte Lizenzen und entfernte Geräte bekommen nichts. Die Lizenzprüfung nimmt zusätzlich `version` an.
- Fertiger PHP-Client `clients/php/WeitblickUpdate.php`: prüft Signatur und Prüfsumme, sichert jede ersetzte Datei, lässt `config/` und `storage/` in Ruhe, stellt bei Fehlern den alten Stand wieder her und meldet das Ergebnis. Beschreibung in `docs/UPDATES.md`.

**Datenbank:** `010_updates.sql` (neue Tabellen `releases`, `release_installs`, Spalten `activations.version` und `version_seen_at`), läuft beim ersten Aufruf automatisch.

**Update:** Dateien ersetzen außer `config/config.php` und `storage/`. Den Ordner `storage/releases/` (mit `.htaccess` und `eingang/`) mit hochladen. Damit die Produkte Updates anzeigen, müssen sie den Update-Client einbauen (SafetyHub, ELINA …).

**Tests:** 61 bestanden. Zusätzlich mit Apache geprüft: Upgrade von 1.7.0, Update per Browser angelegt, angekündigt, E-Mail versendet, freigegeben; eine Test-Installation 1.3.0 hat Ankündigung und Update gesehen, 1.4.0 eingespielt (config und storage unverändert) und zurückgemeldet; eine manipulierte Datei wurde abgelehnt und als Fehler gemeldet.

## 1.7.0 – 25.11.2026 · Neue Funktion: Tickets

**Neu**
- Menüpunkt **Tickets**: die zentrale Anlaufstelle für Tickets aus allen Systemen (ELINA, JARVIS, SafetyHub, WEITBLICK-Website und weitere). Nummern `T-2026-0001`.
- **Liste** mit Ansichten Offen, Neu, In Bearbeitung, Wartet, Gelöst, Geschlossen und Alle, Filter nach System (mit Farbe und Zahl offener Tickets), Priorität, „nur meine“ und Suche. Dringende Tickets stehen oben und werden eigens angezeigt.
- **Ticket bearbeiten:** übernehmen, Status, Priorität (Dringend, Hoch, Normal, Niedrig), Art (Störung, Fehler, Frage, Wunsch, Sonstiges), zuweisen (mit Mail an die Person), Kunde verknüpfen, interne Notizen. **Antworten** stehen im Verlauf, das meldende System sieht sie, und auf Wunsch gehen sie per E-Mail an den Melder.
- **Schnittstelle für die Systeme** (`/api/v1/tickets`): Ticket melden, Status und Antworten abfragen, Nachtrag schicken, geänderte Tickets abholen. **Jedes System hat seinen eigenen Schlüssel** (unter Tickets → Systeme & Schlüssel, nur der Hash wird gespeichert), sieht nur seine eigenen Tickets und nie interne Notizen. Gleiche Referenz legt kein zweites Ticket an. Falsche Schlüssel werden nach 10 Versuchen in 15 Minuten gesperrt.
- **Systeme** ELINA, JARVIS, SafetyHub und WEITBLICK Website sind vorangelegt; weitere lassen sich anlegen. Je System: Farbe, Produkt, Standard-Zuständige, eigene Benachrichtigungsadressen, aktiv, für JARVIS sichtbar.
- Kunde wird über die E-Mail des Melders erkannt, auch wenn er nur Lizenznehmer ist.
- Neue Vorlagen im E-Mail-Designer: „Ticket: Benachrichtigung ans Team“, „Ticket: Zugewiesen“, „Ticket: Antwort“.
- **Cockpit:** Kachel „offene Tickets“ und die wichtigsten offenen Tickets. **JARVIS:** Tickets im Tagesbriefing und in der Suche.
- Fertiger PHP-Client `clients/php/WeitblickTickets.php`, Beschreibung mit Beispielen für PHP, Python und curl in `docs/TICKETS.md`.

**Datenbank:** `009_tickets.sql` (neue Tabellen `ticket_systems`, `tickets`, `ticket_events`), läuft beim ersten Aufruf automatisch.

**Update:** Dateien ersetzen außer `config/config.php` und `storage/`. Danach unter Tickets → Systeme & Schlüssel je System einen Schlüssel erzeugen und im jeweiligen System hinterlegen.

**Tests:** 57 bestanden.

## 1.6.0 – 25.11.2026 · Neue Funktion: Module je Lizenzpaket

**Neu**
- **Modulkatalog je Produkt** unter Produkte → Module (eine Zeile je Modul „CODE = Name“). SafetyHub ist mit 8 Modulen vorbelegt: Arbeitsmittel, Unterweisung & Lernbereich, Monteure & Portal, Sicherheit am Bau, Unfälle & AUVA, Nachweise/Arbeitsstoffe/PSA, SVP-Paket, KI-Assistent.
- **Module und Benutzerkonten je Lizenzpaket:** beim Anlegen anhaken (es erscheinen nur die Module des gewählten Produkts), im Paket jederzeit aufstocken oder reduzieren – ohne neuen Schlüssel. Jede Änderung steht im Protokoll.
- **Lizenz-API:** Für Produkte mit Modulen enthalten Antwort und signierte Bescheinigung `modules` und `max_users` (`v` = 2). Andere Produkte bleiben unverändert. Damit funktioniert die Firmenlizenz von SafetyHub 1.3.0 (Basis + Module).

**Datenbank:** `008_module.sql` (Spalten `products.modules`, `license_packages.modules`, `license_packages.max_users`), läuft beim ersten Aufruf automatisch.

**Update:** Dateien ersetzen außer `config/config.php` und `storage/`. Danach unter Produkte → SafetyHub → Module die Liste prüfen und bei bestehenden SafetyHub-Paketen die Module anhaken.

**Tests:** 51 bestanden. Zusätzlich gegen SafetyHub 1.3.0 geprüft (gültig, Module aufgestockt, Paket gesperrt und entsperrt).

## 1.5.0 – 25.11.2026 · Neue Funktion: JARVIS

**Neu**
- Menüpunkt **JARVIS** mit dem **Tagesbriefing**: Termine heute, neue und liegengebliebene Anfragen, ablaufende Angebote und alte Entwürfe, fällige und überfällige Aufträge, ablaufende oder nicht versendete Lizenzen. Alles kommt aus den Daten des Admincenters, nichts ist geschätzt. Der Satz „Heute: …“ steht auch oben im Cockpit.
- **Briefing per E-Mail** jeden Morgen ab einer wählbaren Uhrzeit (Cronjob oder erster Aufruf des Cockpits), mit Testversand. Neue Vorlage „JARVIS: Tagesbriefing“ im E-Mail-Designer.
- **Suche** über Kunden, Anfragen, Angebote, Aufträge und Lizenzen.
- **Vorschläge von JARVIS:** Antwortentwürfe zu Anfragen und Notizen zu Anfragen oder Kunden, mit Quellen. „In Antwort übernehmen“ setzt den Entwurf ins Antwortfeld der Anfrage, gesendet wird erst mit „Antwort senden“. Notizen landen im Verlauf der Anfrage bzw. beim Kunden. Verwerfen ist möglich, alles steht im Protokoll.
- **Schnittstelle für den JARVIS-Dienst** (`/api/v1/jarvis/…`, Schlüssel unter JARVIS → Einstellungen, nur der Hash wird gespeichert): Status, Briefing, Suche, Vorschlag ablegen. JARVIS kann darüber nichts senden, ändern oder löschen, geliefert werden nur WEITBLICK-Daten. Falsche Schlüssel werden nach 10 Versuchen in 15 Minuten gesperrt. Gleiche `ref` legt keinen doppelten Vorschlag an.

**Datenbank:** `007_jarvis.sql` (neue Tabelle `jarvis_suggestions`), läuft beim ersten Aufruf automatisch.

**Update:** Dateien ersetzen außer `config/config.php` und `storage/`. Danach unter JARVIS → Einstellungen das tägliche Briefing einschalten und, sobald der JARVIS-Dienst so weit ist, dort einen Schlüssel erzeugen.

**Tests:** 49 bestanden.

## 1.4.0 – 24.11.2026 · Neue Funktion: Angebote & Aufträge

**Neu**
- Menüpunkte **Angebote** und **Aufträge**. Nummern `AN-2026-0001` und `AU-2026-0001`.
- **Angebot erstellen** aus einer Anfrage (Kunde, Betreff und Anfrage sind vorausgefüllt), beim Kunden oder frei. Positionen mit Menge, Einheit, Einzelpreis, Rabatt und Steuersatz je Position, Gültigkeit, Einleitung und Schlusstext. Summen rechnen live mit.
- **Angebots-PDF** mit Logo aus dem E-Mail-Designer, Briefkopf, Fußzeile mit Bank und UID, Seitenzahlen und Seitenumbruch bei langen Angeboten. Ohne Fremdbibliothek.
- **Versand per E-Mail** mit PDF im Anhang und Link zum **Online-Angebot**. Der Kunde kann dort annehmen oder ablehnen (mit Nachricht); das Team bekommt eine Mail. Neue Vorlagen „Angebot: Versand an den Kunden“ und „Angebot: Kunde hat entschieden“ im E-Mail-Designer.
- **Annahme erzeugt automatisch einen Auftrag** (online oder per Knopf). Aufträge mit Status Offen, In Arbeit, Erledigt, Storniert, Fälligkeit und Notizen; auch ohne Angebot anlegbar.
- Angebot kopieren, abgelaufene Angebote werden markiert, Anfrage wechselt beim Versand auf „Wartet auf Kunden“ und nach der Annahme auf „Erledigt“.
- **Preisliste für Lizenzen** unter Produkte → Preise: Staffelpreise je Edition (Standard, Business) und Abrechnung (pro Jahr, pro Monat, einmalig), z. B. ab 1, ab 5, ab 10 Lizenzen, dazu optional eine einmalige Einrichtungsgebühr. Im Angebot Produkt und Edition wählen: Bezeichnung, Einheit und Staffelpreis werden eingesetzt und passen sich bei geänderter Anzahl an, die Einrichtung kommt als eigene Position dazu. Ein von Hand geänderter Preis bleibt stehen.
- **Firmendaten** unter Angebote → Firmendaten: Adresse, Kontakt, UID, Firmenbuch, Bank, Steuersatz, Kleinunternehmerregelung, Gültigkeit, Zahlungsbedingungen, Standardtexte.
- Cockpit zeigt offene Angebote, laufende Aufträge und bald ablaufende Angebote; Anfrage und Kunde zeigen ihre Angebote und Aufträge.

**Datenbank:** `005_angebote_auftraege.sql` (neue Tabellen `quotes`, `quote_items`, `orders`) und `006_preise.sql` (neue Tabelle `product_prices`, Spalte `products.setup_fee`), laufen beim ersten Aufruf automatisch.

**Update:** Dateien ersetzen außer `config/config.php` und `storage/`. Danach unter Angebote → Firmendaten Adresse, UID und Bank eintragen und unter Produkte → Preise die Preislisten.

**Tests:** 45 bestanden.

## 1.3.0 – 24.11.2026 · Neue Funktion: Kalender

**Neu**
- Menüpunkt **Kalender** mit Wochen- und Monatsansicht (am Handy als Liste).
- Eigene Termine mit Uhrzeit oder ganztägig (auch mehrtägig), Ort, Notiz, verknüpft mit Kunde und Anfrage. In der Anfrage gibt es „+ Termin anlegen“, beim Kunden stehen seine Anfragen und Termine.
- **Outlook / Microsoft 365 und Google Kalender** einbinden: veröffentlichte ICS-Adresse eintragen, die Termine erscheinen in eigener Farbe. Abgleich alle 15 Minuten beim Öffnen von Kalender oder Cockpit, per Knopf oder Cronjob. Serientermine, Ausnahmen, verschobene Einzeltermine, Sommerzeit und Outlook-Zeitzonen werden richtig gerechnet. Die Adressen werden verschlüsselt gespeichert.
- **Admincenter-Termine in Outlook und Google:** geheime Abo-Adresse (ICS) unter Kalender → Einstellungen.
- Cockpit zeigt die Termine von heute und morgen.
- Ein Cronjob für alles: `…?r=/api/v1/cron&token=…` ruft Postfach und Kalender ab (die bisherige Adresse `/api/v1/cron/anfragen` geht weiter).

**Datenbank:** `004_kalender.sql` (neue Tabellen `calendar_feeds`, `calendar_events`), läuft beim ersten Aufruf automatisch.

**Update:** Dateien ersetzen außer `config/config.php` und `storage/`. Danach unter Kalender → „Outlook & Google verbinden“ die Kalender eintragen.

**Tests:** 38 bestanden.

## 1.2.0 – 24.11.2026 · Neue Funktion: Anfragen

**Neu**
- Menüpunkt **Anfragen** mit Ansichten Offen, Neu, Wartet auf Kunden, Erledigt, Spam und Suche. Jede Anfrage bekommt eine Nummer (`A-2026-0001`).
- **Website-Formular:** fertiger HTML-Code unter Anfragen → Einstellungen. Schutz über Formular-Schlüssel, unsichtbare Spam-Falle und höchstens 5 Anfragen je 10 Minuten und Absender. Danke-Seite frei wählbar, Versand per JavaScript für freigegebene Websites möglich.
- **E-Mail-Postfach:** ruft ungelesene Mails per IMAP ab (z. B. anfrage@weitblick.at bei World4You), legt Anfragen an und markiert die Mails als gelesen. Antworten des Kunden mit der Anfragenummer im Betreff landen bei der richtigen Anfrage. Abruf beim Öffnen der Seite (höchstens alle 5 Minuten), per Knopf oder per Cronjob-Adresse. Das Passwort wird verschlüsselt gespeichert. Kein PHP-imap nötig.
- **Manuell erfassen** für Anrufe und Gespräche.
- Bearbeiten: Status, Zuständigkeit, interne Notizen, Verlauf, frühere Anfragen desselben Absenders, Kunde verknüpfen oder aus der Anfrage neu anlegen (bekannte E-Mail-Adressen werden automatisch zugeordnet).
- **Antworten direkt aus der Anfrage**, gestaltet über den E-Mail-Designer, mit Anfragenummer im Betreff.
- Drei neue Vorlagen im E-Mail-Designer: Benachrichtigung ans Team, Eingangsbestätigung, Antwort.
- Cockpit zeigt neue und offene Anfragen.

**Verbessert**
- E-Mail-Kästen lassen Zeilen ohne Wert weg (z. B. „Telefon:“ ohne Nummer).

**Datenbank:** `003_anfragen.sql` (neue Tabellen `inquiries`, `inquiry_events`), läuft beim ersten Aufruf automatisch – auch wenn zuerst das Website-Formular oder die Lizenz-API aufgerufen wird.

**Update:** Dateien ersetzen außer `config/config.php` und `storage/`. Danach unter Anfragen → Einstellungen Postfach und Benachrichtigung eintragen und den Formular-Code auf der Website einbauen.

**Tests:** 32 bestanden.

## 1.1.0 – 24.11.2026 · Neue Funktion: E-Mail-Designer

**Neu**
- Menüpunkt **E-Mail-Designer** (nur Administratoren): Firmenname, Absender, Antwortadresse, Logo-Upload, Haupt- und Hintergrundfarbe, Fußzeile.
- Vorlagen je Anlass mit eigenem Betreff und Text, Platzhaltern (`{{produkt}}`, `{{lizenzschluessel}}` …) und einfacher Gestaltung: `**fett**`, Kasten `[[box]]`, Schaltfläche `[[button Text | Link]]`.
- Vorschau mit Beispieldaten direkt neben dem Text, Testmail an die eigene Adresse, Zurücksetzen auf den Standardtext.
- Alle Mails gehen jetzt als gestaltete HTML-Mail mit Textfassung raus (Outlook, Gmail, Handy).
- Lizenzschlüssel-Mail nutzt die Vorlage „Lizenzschlüssel“.

**Datenbank:** `002_email_designer.sql` (neue Tabelle `email_templates`), läuft beim ersten Aufruf automatisch.

**Update:** Dateien ersetzen außer `config/config.php` und `storage/`. Ordner `public/uploads/` muss beschreibbar sein (für das Logo). Absender aus `config.php` gilt weiter, bis er im Designer geändert wird.

**Tests:** 23 bestanden.

## 1.0.1 – 24.11.2026 · Korrektur

**Behoben**
- Einrichtung und alle Seiten liefen auf Webhosting ohne funktionierendes mod_rewrite (z. B. World4You im Unterordner) in einen 404-Fehler. Das Admincenter nutzt jetzt standardmäßig Adressen wie `index.php?r=/einrichtung`, die überall funktionieren. Schöne Adressen bleiben mit `'pretty_urls' => true` möglich.
- Der Pfad des Admincenters wird automatisch erkannt; `base_path` muss nicht mehr gesetzt werden.
- `.htaccess` verursacht keinen Serverfehler mehr, wenn mod_rewrite fehlt. Aufruf des Ordners `admincenter/` leitet nach `public/` weiter.

**Datenbank:** keine Änderung. **Tests:** 19 bestanden, zusätzlich auf Apache 2.4 im Unterordner mit und ohne mod_rewrite durchgeklickt.

## 1.0.0 – 24.11.2026 · Hauptversion (offizieller Start)

**Neu**
- Kern: Anmeldung mit Passwort und optionaler Zwei-Faktor-Anmeldung (TOTP), Rollen Administrator / Mitarbeiter / Nur lesen, Sperre nach 10 Fehlversuchen in 15 Minuten, CSRF-Schutz, Protokoll aller Vorgänge, Modul-System, System & Update mit automatischen Datenbank-Updates, Ersteinrichtung im Browser.
- Kunden: Kundenkartei mit Suche und Übersicht der Lizenzpakete.
- Produkte: SafetyHub, ELINA, LOGIG-PRO, JARVIS, Ticketcenter vorangelegt; weitere anlegbar. A.R.I.S. ausgenommen.
- Lizenzen: Pakete mit 1/5/10/25/beliebig vielen Lizenzen, Edition, Laufzeit, Geräte je Lizenz. Ein Schlüssel je E-Mail, nur als Hash gespeichert, einmalige Anzeige, Versand per E-Mail. Sperren, Entsperren, Widerrufen, Neu ausstellen, Übertragen, Aufstocken, Verlängern, Geräte entfernen.
- Lizenz-API `POST /api/v1/license/validate` mit Ed25519-signierter Bescheinigung, `GET /api/v1/public-key`, Begrenzung von Fehlversuchen.
- PHP-Lizenz-Client mit Zwischenspeicher und Kulanzfrist.
- Cockpit: ablaufende Pakete (30 Tage), unversendete Lizenzen, letzte Vorgänge.

**Datenbank:** Erstanlage `001_core_und_lizenzen.sql` (users, audit_log, settings, login_attempts, customers, products, license_packages, licenses, activations).

**Tests:** 18 automatische Tests gegen MariaDB 10.11 bestanden.

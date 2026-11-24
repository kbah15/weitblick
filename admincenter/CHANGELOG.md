# Änderungsprotokoll – WEITBLICK Admincenter

Versionsregeln: HAUPT.NEBEN.KORREKTUR wie bei SafetyHub und ELINA. Neuester Eintrag oben.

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

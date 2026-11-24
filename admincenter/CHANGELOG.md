# Änderungsprotokoll – WEITBLICK Admincenter

Versionsregeln: HAUPT.NEBEN.KORREKTUR wie bei SafetyHub und ELINA. Neuester Eintrag oben.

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

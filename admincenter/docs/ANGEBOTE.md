# Angebote & Aufträge (ab 1.4.0)

Angebote werden im Admincenter erstellt, als PDF versendet und vom Kunden online angenommen. Aus jeder Annahme entsteht ein Auftrag. Rechnungen bleiben im bestehenden Rechnungsprogramm.

## Einrichten: Firmendaten
Angebote → **Firmendaten** (nur Admin): Firmenname, Adresse, Telefon, E-Mail, Web, UID, Firmenbuch, Bank, IBAN, BIC, Steuersatz (Standard 20 %), Kleinunternehmerregelung, Gültigkeit in Tagen (Standard 30), Zahlungsbedingungen sowie Einleitung und Schlusstext für neue Angebote.
Logo und Farbe kommen aus dem E-Mail-Designer. Ohne eigene Angabe werden Name und E-Mail aus dem E-Mail-Designer verwendet.

Kleinunternehmer: Alle Positionen werden ohne Umsatzsteuer gerechnet, im PDF steht „Umsatzsteuerbefreit – Kleinunternehmer gemäß § 6 Abs. 1 Z 27 UStG.“

## Preisliste für Lizenzen
Produkte → Spalte „Preise“ (bearbeiten nur Admin). Je Zeile: Edition (Standard, Business), Abrechnung (pro Jahr, pro Monat, einmalig), ab wie vielen Lizenzen und der Nettopreis je Lizenz. Jede Kombination aus Edition und Abrechnung braucht einen Preis ab 1 Lizenz. Beispiel:

| Edition | Abrechnung | Ab Lizenzen | Preis je Lizenz |
|---|---|---|---|
| Standard | pro Jahr | 1 | 99,00 |
| Standard | pro Jahr | 5 | 89,00 |
| Standard | pro Jahr | 10 | 79,00 |
| Business | pro Jahr | 1 | 149,00 |

Bei 12 Lizenzen Standard gilt also 79,00 je Lizenz. Die Beträge oben sind nur ein Beispiel. Optional gibt es je Produkt eine einmalige Einrichtungsgebühr. INTERN und TEST werden nicht verkauft und haben keine Preise.

## Angebot erstellen
- In einer Anfrage „Angebot erstellen“: Empfänger, E-Mail, Kunde und Titel sind vorausgefüllt.
- Beim Kunden oder unter Angebote → „+ Neues Angebot“.

Positionen: Beschreibung (mehrzeilig), Menge, Einheit, Einzelpreis netto, Rabatt in %, Steuersatz. Zahlen dürfen deutsch („1.234,50“) eingegeben werden. Leere Zeilen werden ignoriert. Nummer: `AN-JJJJ-NNNN`.

Über „Produkt …“ in einer Position wird ein Eintrag aus der Preisliste übernommen (z. B. „SafetyHub Standard (pro Jahr)“): Bezeichnung, Einheit „Lizenz/Jahr“ und der Staffelpreis werden eingesetzt. Ändert sich die Anzahl, rechnet der Preis mit; wer den Preis von Hand ändert, behält seinen Preis. Ist eine Einrichtungsgebühr hinterlegt, kommt sie als eigene Position „Einrichtung …“ dazu. Bei einer Anfrage mit Produkt wird die erste Preisstaffel schon vorausgefüllt.

## Versenden und Online-Annahme
„Angebot senden“ verschickt die Vorlage **Angebot: Versand an den Kunden** (im E-Mail-Designer anpassbar) mit dem PDF im Anhang und einem Knopf zum Online-Angebot. Das Angebot steht danach auf „Gesendet“, eine verknüpfte Anfrage auf „Wartet auf Kunden“.

Die Online-Seite hat eine geheime Adresse (`…?r=/api/v1/angebot&t=…`). Der Kunde sieht alle Positionen, lädt das PDF und kann annehmen oder ablehnen, optional mit Nachricht. Das Team bekommt die Vorlage **Angebot: Kunde hat entschieden**. Abgelaufene, nicht gesendete oder bereits entschiedene Angebote lassen sich online nicht mehr entscheiden.

Telefonische Zusage: im Angebot unter „Antwort des Kunden eintragen“ → „Angenommen → Auftrag anlegen“ bzw. „Abgelehnt“.

## Aufträge
Bei einer Annahme entsteht automatisch ein Auftrag (`AU-JJJJ-NNNN`) mit Kunde, Betrag und Bezug zum Angebot; die Anfrage wird auf „Erledigt“ gesetzt. Aufträge haben die Status Offen, In Arbeit, Erledigt und Storniert, eine Fälligkeit und Notizen. Aufträge ohne Angebot: Aufträge → „+ Auftrag ohne Angebot“.

## Datenbank
`005_angebote_auftraege.sql`: Tabellen `quotes`, `quote_items`, `orders`. `006_preise.sql`: Tabelle `product_prices`, Spalte `products.setup_fee`. Laufen beim ersten Aufruf automatisch.

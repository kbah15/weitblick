# JARVIS (ab 1.5.0)

JARVIS läuft als **eigener Dienst** (Repository `kbah15/JARVIS`). Das Admincenter ist für JARVIS eine Quelle im Kontext **WEITBLICK**: JARVIS liest, was ansteht, und macht Vorschläge. Entschieden wird im Admincenter.

Grundsätze (aus der JARVIS-Architektur übernommen):
- JARVIS schlägt vor, ein Mensch entscheidet. Über die Schnittstelle kann nichts gesendet, geändert oder gelöscht werden.
- Nur WEITBLICK-Daten. Das Admincenter enthält keine Daten aus PRIVAT, POLITIK, ELINA oder ENERGIE und liefert auch keine.
- Keine erfundenen Zahlen: Briefing und Suche zeigen nur, was in der Datenbank steht.
- Vorschläge tragen ihre Quellen (Titel und Adresse) mit.
- Der Schlüssel wird nur als Hash gespeichert und gehört nicht in Git, Notion oder Protokolle.

## Im Admincenter
- **JARVIS** im Menü: Tagesbriefing, offene Vorschläge, Suche, zuletzt entschiedene Vorschläge.
- **Cockpit:** der Satz „Heute: …“ aus dem Briefing und die Zahl offener Vorschläge.
- **JARVIS → Einstellungen** (Admin): Schlüssel erzeugen oder widerrufen, Tagesbriefing per E-Mail (Adresse, ab Uhrzeit), Adresse der JARVIS-Oberfläche für den Knopf „JARVIS öffnen“.

Das Briefing per E-Mail geht einmal am Tag hinaus, sobald nach der eingestellten Uhrzeit der Cronjob `…?r=/api/v1/cron&token=…` (siehe Anfragen → Einstellungen) läuft oder jemand das Cockpit öffnet.

## Schnittstelle für den JARVIS-Dienst

Basis: `https://<domain>/admincenter/public/index.php?r=/api/v1/jarvis/…`
Anmeldung: Kopfzeile `Authorization: Bearer jv_…` (falls der Hoster diese Kopfzeile verwirft: `X-Jarvis-Token: jv_…`).
Falsche Schlüssel: nach 10 Versuchen in 15 Minuten antwortet die Schnittstelle mit 429.
Jede Antwort enthält `"context": "WEITBLICK"`.

| Methode | Pfad | Zweck |
|---|---|---|
| GET | `/api/v1/jarvis/status` | Verbindung prüfen, Version |
| GET | `/api/v1/jarvis/briefing` | Tagesbriefing |
| GET | `/api/v1/jarvis/suche&q=…` | Suche (mind. 2 Zeichen) |
| POST | `/api/v1/jarvis/vorschlag` | Vorschlag ablegen |

### Briefing
```json
{"context":"WEITBLICK","date":"2026-11-25","summary":"Heute: 2 Termine, 1 neue Anfrage.","count":3,
 "sections":[{"key":"termine","title":"Termine heute","items":[{"text":"10:00–11:30 Vorführung SafetyHub","detail":"Teams","level":"info","url":"https://…"}]},
             {"key":"anfragen","title":"Anfragen","items":[…]}, {"key":"tickets",…}, {"key":"angebote",…}, {"key":"auftraege",…}, {"key":"lizenzen",…}, {"key":"vorschlaege",…}]}
```
`level` ist `info` oder `warn` (überfällig, abgelaufen, seit 3 Tagen ohne Antwort).

### Vorschlag ablegen
```json
POST /api/v1/jarvis/vorschlag
{"kind":"reply","inquiry_id":12,"title":"Antwortentwurf: Preis SafetyHub",
 "body":"Guten Tag Frau Muster,\n\n…","ref":"mail-AAMk…",
 "sources":[{"title":"Preisliste SafetyHub","url":"https://…"}]}
```
- `kind`: `reply` (Antwortentwurf, braucht `inquiry_id` einer Anfrage mit E-Mail) oder `note` (Notiz, braucht `inquiry_id` oder `customer_id`).
- `title` bis 255 Zeichen, `body` bis 10 000 Zeichen, höchstens 10 Quellen (nur http/https).
- `ref` (optional, bis 100 Zeichen aus `A–Z a–z 0–9 . _ : -`): gleicher `ref` legt keinen zweiten Vorschlag an. Antwort dann 200 mit `"created": false`, sonst 201.
- Fehler: 422 mit `message`.

Übernehmen im Admincenter: ein Antwortentwurf wird ins Antwortfeld der Anfrage gesetzt und erst mit „Antwort senden“ verschickt. Eine Notiz kommt in den Verlauf der Anfrage bzw. in die Notizen des Kunden.

## Für den JARVIS-Dienst (nächste Schritte dort)
Der JARVIS-Dienst ist derzeit ein lokaler Prototyp ohne Anmeldung und ohne KI-Gateway. Laut seiner eigenen Roadmap kommen zuerst Anmeldung (OIDC), Zugriffsregeln und Quellenregister. Danach kann er das Admincenter als Quelle „WEITBLICK“ eintragen: Schlüssel serverseitig hinterlegen (nicht im Browser-Code), Briefing und Suche abrufen, Vorschläge ablegen. Weil JARVIS nur lokal lauscht, holt JARVIS die Daten ab – das Admincenter verbindet sich nie selbst mit JARVIS.

## Datenbank
`007_jarvis.sql`: Tabelle `jarvis_suggestions` (Art, Titel, Text, Anfrage, Kunde, Quellen, ref, Status, Entscheidung).

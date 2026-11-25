# Tickets (ab 1.7.0)

Das Admincenter ist die **zentrale Anlaufstelle für alle Tickets**: ELINA, JARVIS, SafetyHub, die WEITBLICK-Website und jedes weitere System melden ihre Tickets hierher. Bearbeitet wird alles an einem Ort.

## Im Admincenter

- **Tickets** im Menü: Liste mit Ansichten Offen, Neu, In Bearbeitung, Wartet, Gelöst, Geschlossen, Alle. Filter nach System (Leiste mit Farbpunkt und Zahl offener Tickets), Priorität, „nur meine“ und Suche (Nummer, Titel, Text, Melder, Referenz). Dringende Tickets stehen oben und werden als Hinweis angezeigt.
- **Ticket** (`T-2026-0001`): System, Referenz des Systems, Art (Störung, Fehler, Frage, Wunsch, Sonstiges), Priorität (Dringend, Hoch, Normal, Niedrig), Melder, Kunde, Produkt, Zuständig, Angaben vom System (Version, Seite …), Verlauf.
- **Bearbeiten:** Übernehmen, Status, Priorität, Zuweisen (die Person bekommt eine Mail, außer sie weist sich selbst zu), Kunde verknüpfen, **interne Notiz** (nur im Admincenter sichtbar).
- **Antworten:** Die Antwort steht im Verlauf, das meldende System sieht sie über die Schnittstelle und sie geht auf Wunsch per E-Mail an den Melder (Vorlage „Ticket: Antwort“). Danach: „Wartet auf Rückmeldung“, „Gelöst“ oder „In Bearbeitung lassen“.
- **Ticket erfassen** von Hand (Telefon, Gespräch, Mail), optional einem System zugeordnet.
- **Cockpit:** Kachel „offene Tickets“ (rot bei dringenden) und die wichtigsten offenen Tickets.
- **JARVIS:** Tickets stehen im Tagesbriefing (dringend/hoch, neu, oder seit 2 Tagen ohne Bewegung) und in der Suche.
- **Tickets → Systeme & Schlüssel** (Admin): je System Name, Kürzel, Farbe, Produkt, Standard-Zuständige, eigene Benachrichtigungsadressen, aktiv, „für JARVIS sichtbar“; Schlüssel erzeugen und widerrufen. Darunter die allgemeinen Empfänger für neue Tickets.

Kunden werden automatisch erkannt: über die E-Mail des Melders beim Kunden oder, falls er nur Lizenznehmer ist, über seine Lizenz.

Vorangelegt sind **ELINA**, **JARVIS**, **SafetyHub** und **WEITBLICK Website** (noch ohne Schlüssel). ELINA ist im JARVIS-Dienst ein eigener Kontext, darum ist „für JARVIS sichtbar“ bei ELINA zunächst aus. Im Admincenter selbst (Liste, Cockpit, Briefing-Mail) sieht man alle Tickets.

## Schnittstelle für die Systeme

Basis: `https://<domain>/admincenter/public/index.php?r=/api/v1/tickets`
(mit `pretty_urls`: `https://<domain>/api/v1/tickets`)

Anmeldung: Kopfzeile `Authorization: Bearer tk_…` (falls der Hoster diese Kopfzeile verwirft: `X-Ticket-Key: tk_…`). Jedes System hat seinen eigenen Schlüssel. Gespeichert wird nur der Hash; der Schlüssel gehört nicht in Git, Notion oder Protokolle.

Regeln:
- Ein System sieht nur **seine eigenen** Tickets und nie interne Notizen, Zuständige oder Prioritätswechsel.
- Gleiche `external_ref` vom selben System legt **kein zweites Ticket** an (Antwort 200 statt 201, `"created": false`). So kann ein System bei Netzwerkfehlern gefahrlos wiederholen.
- Falsche Schlüssel: nach 10 Versuchen in 15 Minuten antwortet die Schnittstelle mit 429. Höchstens 60 neue Tickets je 10 Minuten und System.
- Deaktivierte Systeme und widerrufene Schlüssel bekommen 401.
- Anfragen höchstens 256 KB, JSON in UTF-8.

| Methode | Pfad | Zweck |
|---|---|---|
| GET | `/api/v1/tickets/status` | Verbindung prüfen, liefert das System |
| POST | `/api/v1/tickets` | Ticket melden |
| GET | `/api/v1/tickets` | eigene Tickets: `&status=alle` (Standard: nur offene), `&seit=2026-11-25T08:00:00Z`, `&limit=50` (max. 200) |
| GET | `/api/v1/tickets/{nummer oder external_ref}` | ein Ticket mit öffentlichem Verlauf |
| POST | `/api/v1/tickets/{nummer oder external_ref}/nachtrag` | weitere Information; holt wartende oder gelöste Tickets zurück in Bearbeitung |

Ohne mod_rewrite hängt der Pfad am `r=`: `…/index.php?r=/api/v1/tickets/T-2026-0007/nachtrag`, Parameter mit `&`: `…?r=/api/v1/tickets&status=alle`.

### Ticket melden

```json
POST /api/v1/tickets
{
  "title": "Export nach Excel bricht ab",
  "description": "Beim Export der Monatsliste kommt „Zeitüberschreitung“.",
  "type": "bug",
  "priority": "high",
  "category": "Export",
  "external_ref": "ELINA-4711",
  "reporter": {"name": "Martin Gruber", "email": "martin.gruber@beispiel.at"},
  "product": "ELINA",
  "context": {"version": "2.4.1", "seite": "/export", "benutzer_id": 17}
}
```

Pflicht: `title` (max. 255 Zeichen), `description`. Alles andere ist optional.

- `type`: `incident` (Störung), `bug` (Fehler), `question` (Frage), `request` (Wunsch), `other` (Standard). Deutsch geht auch: `störung`, `fehler`, `frage`, `wunsch`, `sonstiges`.
- `priority`: `low`, `normal` (Standard), `high`, `urgent`. Auch `niedrig`, `hoch`, `dringend`, `kritisch`, `critical`.
- `reporter_name` / `reporter_email` gehen statt `reporter` auch.
- `product`: Produktcode; ohne Angabe gilt das Produkt, das beim System eingestellt ist.
- `context`: höchstens 30 Angaben, Werte werden als Text gespeichert (max. 2000 Zeichen je Wert). Keine Passwörter oder Schlüssel hineinschreiben.

Antwort `201` (neu) oder `200` (gleiche `external_ref` schon vorhanden):

```json
{"created": true, "number": "T-2026-0007", "external_ref": "ELINA-4711", "title": "Export nach Excel bricht ab",
 "type": "bug", "priority": "high", "status": "new", "status_label": "Neu", "open": true,
 "created_at": "2026-11-25T19:12:03Z", "updated_at": "2026-11-25T19:12:03Z", "resolved_at": null, "events": []}
```

Fehler: `400 invalid_json`, `401 unauthorized`, `413 too_large`, `422 invalid` (mit `message` auf Deutsch, z. B. „Bitte einen Titel angeben.“), `429 rate_limited`.

### Status abfragen

`GET /api/v1/tickets/ELINA-4711` (oder die Nummer) liefert dasselbe Objekt mit `events`:

```json
"events": [
  {"type": "status",  "author": "WEITBLICK",      "body": "Neu → In Bearbeitung", "created_at": "…"},
  {"type": "reply",   "author": "Andreas Huber",  "body": "Bitte Version 2.4.2 installieren.", "created_at": "…"},
  {"type": "comment", "author": "Martin Gruber",  "body": "Hat geklappt, danke!", "created_at": "…"}
]
```

`status`: `new`, `open`, `waiting` (wartet auf Rückmeldung), `resolved`, `closed`. `open` ist `true` für die ersten drei.

Für einen Abgleich in Abständen: `GET /api/v1/tickets&status=alle&seit=<Zeit der letzten Abfrage>` liefert alle eigenen Tickets, die sich seither geändert haben (`events` dort nur als Anzahl).

### Nachtrag

```json
POST /api/v1/tickets/T-2026-0007/nachtrag
{"body": "Tritt nur bei mehr als 500 Zeilen auf.", "author": "Martin Gruber"}
```

## Beispiele

**curl**
```bash
curl -s -X POST "https://weitblick.at/admincenter/public/index.php?r=/api/v1/tickets" \
  -H "Authorization: Bearer $WEITBLICK_TICKET_KEY" -H "Content-Type: application/json" \
  -d '{"title":"Test","description":"Verbindung prüfen","priority":"low","external_ref":"test-1"}'
```

**PHP** (SafetyHub, ELINA, Website): fertiger Client in [`clients/php/WeitblickTickets.php`](../clients/php/WeitblickTickets.php)
```php
$tickets = new WeitblickTickets('https://weitblick.at/admincenter/public/index.php?r=', getenv('WEITBLICK_TICKET_KEY'));
$t = $tickets->create(['title' => 'Login geht nicht', 'description' => $text, 'priority' => 'high',
    'external_ref' => 'SH-' . $id, 'reporter' => ['name' => $name, 'email' => $mail], 'context' => ['version' => APP_VERSION]]);
echo $t['number'];                 // T-2026-0007
$t = $tickets->get('SH-' . $id);   // Status und Antworten
```

**Python** (JARVIS)
```python
import os, requests
BASE = "https://weitblick.at/admincenter/public/index.php?r=/api/v1/tickets"
H = {"Authorization": "Bearer " + os.environ["WEITBLICK_TICKET_KEY"]}
r = requests.post(BASE, json={"title": "Briefing-Abruf schlägt fehl", "description": "HTTP 500 seit 07:00",
                              "type": "incident", "priority": "high", "external_ref": "jarvis-2026-11-25-briefing"}, headers=H, timeout=10)
print(r.json()["number"])
```

Der Ticket-Schlüssel von JARVIS ist ein **anderer** als der JARVIS-Schlüssel unter JARVIS → Einstellungen (der darf nur lesen und vorschlagen).

## E-Mail-Vorlagen

- „Ticket: Benachrichtigung ans Team“ – bei jedem neuen Ticket an die Adressen beim System, sonst an die allgemeinen Empfänger, sonst an alle Admins; zusätzlich an den Standard-Zuständigen des Systems.
- „Ticket: Zugewiesen“ – an die Person, der jemand anderer ein Ticket zuweist.
- „Ticket: Antwort“ – Rahmen für Antworten an den Melder. Ist das Anfragen-Postfach eingerichtet, ist es die Antwortadresse.

## Noch nicht enthalten

- Anhänge (Screenshots) und Rückruf an die Systeme (Webhook): die Systeme fragen den Status ab.
- Antworten der Melder per E-Mail landen im Anfragen-Postfach, werden aber noch nicht automatisch dem Ticket zugeordnet.

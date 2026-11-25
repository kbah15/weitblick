# Updates an installierte Produkte (ab Admincenter 1.8.0)

So kündigt das Admincenter neue Versionen von SafetyHub, ELINA, LOGIG-PRO & Co. bei **allen installierten Versionen** an und spielt sie aus. A.R.I.S. ist wie bei der Lizenz ausgenommen.

## Ablauf im Admincenter (Menü **Updates**)

1. **Neues Update:** Produkt, Version (`1.4.0`, Testversion `1.4.0-test.1`), Titel, „Was ist neu?“, Art, Dringlichkeit, ZIP-Datei. Große Dateien per FTP nach `admincenter/storage/releases/eingang/` laden und im Formular auswählen. Das ZIP hat denselben Aufbau wie das normale Produkt-ZIP (z. B. `safetyhub/…`), ohne `config/` und `storage/`.
2. **Ankündigen:** Jede Installation sieht beim nächsten Nachfragen „Update 1.4.0 kommt (am …)“. Download noch nicht möglich. Optional **Ankündigung per E-Mail** an alle aktiven Lizenznehmer des Produkts (Vorlage im E-Mail-Designer).
3. **Freigeben:** Die Installationen bekommen das Update angeboten und installieren es per Klick im Produkt oder – wenn „automatisch installieren erlaubt“ angehakt ist und das Produkt es eingeschaltet hat – per Cronjob. Mit **Verfügbar ab** passiert die Freigabe zum eingestellten Zeitpunkt von selbst.
4. **Zurückziehen:** wird nicht mehr angeboten (z. B. bei einem Fehler). Bereits installierte Versionen bleiben.

Weitere Einstellungen je Update:

| Einstellung | Wirkung |
| --- | --- |
| Mindestversion | Ältere Installationen bekommen zuerst die höchste Version, die sie direkt installieren dürfen (Zwischenschritt). |
| Verteilung (%) | Nur dieser Anteil der Installationen bekommt das Update sofort (fester Topf je Installation), die anderen sehen es als Ankündigung. Später auf 100 % erhöhen. |
| Testversion `-test.N` | Geht nur an Lizenzpakete mit Edition TEST oder INTERN. |
| Dringlichkeit | Normal, Wichtig, Sicherheitsupdate – das Produkt hebt es entsprechend hervor. |

Auf der Seite eines Updates steht jede Installation mit Kunde, gemeldeter Version und Stand (Angeboten, Heruntergeladen, Installiert, Fehlgeschlagen mit Meldung). Die Übersicht zeigt je Produkt, wie viele Installationen auf welcher Version laufen.

## Sicherheit

- Anmeldung mit der **Lizenzbescheinigung**, die das Produkt ohnehin hat (Ed25519-signiert). Gesperrte oder widerrufene Lizenzen, gesperrte Pakete und entfernte Geräte bekommen nichts.
- Die ZIP-Dateien liegen in `storage/releases/` und sind nicht über das Web erreichbar; ausgeliefert wird nur über die Schnittstelle und nur, was der Installation auch angeboten wird.
- Zu jedem Update gibt es ein **signiertes Manifest** (Produkt, Version, SHA-256, Größe). Das Produkt prüft Signatur und Prüfsumme, bevor es etwas einspielt.
- Nach der Ankündigung sind Versionsnummer und Datei fest. Änderungen nur über eine neue Version.

## Schnittstelle

Basisadresse wie bei der Lizenz-API, z. B. `https://<domain>/admincenter/public/index.php?r=`. Alle Aufrufe `POST` mit JSON, Feld `token` = gespeicherte Lizenzbescheinigung.

### `POST /api/v1/updates/check`

```json
{ "token": "<bescheinigung>", "version": "1.3.0" }
```

Antwort:

```json
{
  "product": "SAFETYHUB",
  "current": "1.3.0",
  "update_available": true,
  "update": {
    "release_id": 7, "version": "1.4.0", "title": "Neue Funktion: …", "notes": "• …",
    "kind": "funktion", "priority": "normal", "available_at": null,
    "auto_install": false, "size": 1834221, "sha256": "…", "manifest": "<payload>.<signatur>",
    "released_at": "2026-12-01T17:00:00+00:00"
  },
  "announcement": { "release_id": 8, "version": "1.5.0", "title": "…", "notes": "…", "available_at": "2026-12-15T17:00:00+00:00", … },
  "blocked": null,
  "check_again_hours": 6
}
```

- `update`: jetzt installierbar. `announcement`: angekündigt, noch nicht installierbar. `blocked`: neuere Version, für die zuerst `min_version` nötig ist.
- Die gemeldete Version steht danach im Admincenter.

### `POST /api/v1/updates/download`

`{ "token": "…", "release_id": 7 }` → ZIP (`application/zip`). 404, wenn die Version für diese Installation nicht freigegeben ist.

### `POST /api/v1/updates/report`

`{ "token": "…", "release_id": 7, "status": "installed" | "failed", "version": "1.4.0", "message": "…" }`

### Fehler

`403 invalid_token` (Bescheinigung ungültig/abgelaufen, Lizenz gesperrt, Gerät entfernt – zuerst Lizenz online prüfen), `422 invalid_version`, `429 rate_limited` (30 Fehlversuche in 15 Minuten).

Zusätzlich kann das Produkt bei `POST /api/v1/license/validate` das Feld `version` mitschicken; dann ist die Version auch ohne Update-Client sichtbar.

## PHP-Client

[`clients/php/WeitblickUpdate.php`](../clients/php/WeitblickUpdate.php), eine Datei, arbeitet mit `WeitblickLicense` zusammen:

```php
$upd = new WeitblickUpdate($adminUrl, 'SAFETYHUB', $publicKey, __DIR__ . '/storage/license.json', APP_VERSION, __DIR__);

$info = $upd->check();                 // höchstens alle 6 Stunden online
if ($info['announcement']) { /* Hinweis: Update X kommt am … */ }
if ($info['update'])       { /* Hinweis + Knopf „Jetzt aktualisieren“ für Administratoren */ }

$res = $upd->install();                // Download, Signatur + Prüfsumme, Sicherung, Einspielen, Rückmeldung
$upd->runAuto();                       // Cronjob: nur wenn im Admincenter erlaubt
```

Beim Einspielen:
- `config/`, `storage/` und alles in `$keep` wird nie überschrieben.
- Jede ersetzte Datei wird vorher in `storage/updates/backup-<alte Version>-<Zeit>.zip` gesichert (die letzten 3 bleiben). Schlägt ein Schritt fehl, wird der alte Stand zurückgeschrieben und „Fehlgeschlagen“ gemeldet.
- Während des Einspielens liegt `storage/updates/wartung` (`WeitblickUpdate::inMaintenance()`), z. B. für eine Wartungsseite.
- Datenbankänderungen macht das Produkt wie bisher beim nächsten Aufruf.
- Dateien, die es in der neuen Version nicht mehr gibt, bleiben liegen.

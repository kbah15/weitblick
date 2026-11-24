# Kalender (ab 1.3.0)

## Eigene Termine
Kalender → „+ Termin“, oder in einer Anfrage „+ Termin anlegen“ (Titel, Kunde und Anfrage sind vorausgefüllt), oder beim Kunden.
Zeiten werden in der Datenbank in UTC gespeichert und in der Zeitzone aus `config.php` (`timezone`, Standard Europe/Vienna) angezeigt.

## Outlook / Microsoft 365 und Google Kalender einbinden
Das Admincenter liest die Kalender über ihre **ICS-Adresse** (nur lesen). Dafür braucht es keine App-Registrierung bei Microsoft oder Google.

- **Outlook / Microsoft 365:** outlook.office.com → Einstellungen → Kalender → Freigegebene Kalender → „Kalender veröffentlichen“ → Kalender wählen, „Kann alle Details anzeigen“ → Veröffentlichen → ICS-Link kopieren.
- **Google:** calendar.google.com → ⋮ neben dem Kalender → Einstellungen und Freigabe → „Privatadresse im iCal-Format“.

Unter Kalender → „Outlook & Google verbinden“ Namen, Art, Farbe und Adresse eintragen.
Abgeglichen wird der Zeitraum 31 Tage zurück bis 13 Monate voraus, höchstens alle 15 Minuten (beim Öffnen von Kalender/Cockpit, per „Jetzt abgleichen“ oder per Cronjob).
Unterstützt: Serien (täglich, wöchentlich, monatlich, jährlich inkl. „2. Dienstag“, „letzter Werktag“), Ausnahmen, verschobene Einzeltermine, abgesagte Termine, ganztägige und mehrtägige Termine, Windows-Zeitzonen aus Outlook, Sommerzeit.
Adressen auf private Netze (z. B. 192.168.x.x, localhost) werden abgelehnt.

## Admincenter-Termine in Outlook und Google
Unter Kalender → Einstellungen steht eine geheime Abo-Adresse:

```
https://<domain>/admincenter/public/index.php?r=/api/v1/kalender.ics&token=…
```

- Outlook: Kalender hinzufügen → Aus dem Internet abonnieren.
- Google: Weitere Kalender → + → Per URL.

Outlook und Google aktualisieren Abos selbst, je nach Anbieter alle paar Stunden. Eine neue Abo-Adresse macht die alte ungültig.

## Cronjob
`https://<domain>/admincenter/public/index.php?r=/api/v1/cron&token=…` (Token unter Anfragen → Einstellungen) ruft Postfach und Kalender ab.

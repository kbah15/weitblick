<?php
declare(strict_types=1);

namespace Admincenter\Mail;

use Admincenter\Core\Db;

/**
 * Vorlagen je Anlass. Jedes Modul trägt hier seine Anlässe mit Standardtext und Platzhaltern ein.
 *
 * Textsyntax (bewusst einfach, damit man sie ohne HTML schreiben kann):
 *   **fett**                       → fett
 *   Leerzeile                      → neuer Absatz
 *   [[box]] … [[/box]]             → hervorgehobener Kasten; Zeilen "Bezeichnung: Wert" werden zur Tabelle
 *   [[button Text | https://…]]    → Schaltfläche
 *   {{platzhalter}}                → wird beim Versand ersetzt
 */
final class MailTemplates
{
    /** Platzhalter, die in jeder Vorlage gehen. */
    public const GLOBAL_PLACEHOLDERS = [
        'firma' => 'Name aus dem E-Mail-Designer (z. B. WEITBLICK)',
        'datum' => 'heutiges Datum',
    ];

    private const INQUIRY_PLACEHOLDERS = [
        'nummer' => 'Anfragenummer, z. B. A-2026-0007',
        'name' => 'Name des Absenders',
        'unternehmen' => 'Unternehmen des Absenders',
        'email' => 'E-Mail-Adresse des Absenders',
        'telefon' => 'Telefonnummer',
        'betreff' => 'Betreff der Anfrage',
        'nachricht' => 'Text der Anfrage',
        'produkt' => 'Produkt, falls angegeben',
        'quelle' => 'Website, E-Mail oder Manuell',
    ];

    private const TICKET_PLACEHOLDERS = [
        'nummer' => 'Ticketnummer, z. B. T-2026-0001',
        'titel' => 'Titel des Tickets',
        'beschreibung' => 'Beschreibung des Tickets',
        'system' => 'meldendes System, z. B. ELINA',
        'prioritaet' => 'Dringend, Hoch, Normal oder Niedrig',
        'art' => 'Störung, Fehler, Frage, Wunsch oder Sonstiges',
        'status' => 'aktueller Status',
        'melder' => 'Name oder E-Mail des Melders',
        'email' => 'E-Mail des Melders',
        'kunde' => 'verknüpfter Kunde',
        'kontext' => 'Zusatzangaben des Systems (Version, Seite …)',
        'link' => 'Link zum Ticket im Admincenter',
    ];

    private const TICKET_SAMPLE = [
        'nummer' => 'T-2026-0001',
        'titel' => 'Export nach Excel bricht ab',
        'beschreibung' => "Beim Export der Monatsliste kommt die Meldung „Zeitüberschreitung“.",
        'system' => 'ELINA',
        'prioritaet' => 'Hoch',
        'art' => 'Fehler',
        'status' => 'In Bearbeitung',
        'melder' => 'Martin Gruber',
        'email' => 'martin.gruber@beispiel.at',
        'kunde' => 'Bauhof Testdorf',
        'kontext' => "version: 2.4.1\nseite: /export",
        'link' => 'https://weitblick.at/admincenter/',
    ];

    private const QUOTE_PLACEHOLDERS = [
        'nummer' => 'Angebotsnummer, z. B. AN-2026-0001',
        'titel' => 'Titel des Angebots',
        'empfaenger' => 'erste Zeile des Empfängers (Firma)',
        'betrag' => 'Gesamtbetrag brutto',
        'netto' => 'Summe netto',
        'gueltig_bis' => 'Ablauf des Angebots',
        'link' => 'Link zum Online-Angebot (ansehen und annehmen)',
    ];

    private const QUOTE_SAMPLE = [
        'nummer' => 'AN-2026-0001',
        'titel' => 'SafetyHub für 12 Mitarbeiter',
        'empfaenger' => 'Musterfirma GmbH',
        'betrag' => '€ 2.880,00',
        'netto' => '€ 2.400,00',
        'gueltig_bis' => '31.12.2026',
        'link' => 'https://weitblick.at/admincenter/',
    ];

    private const INQUIRY_SAMPLE = [
        'nummer' => 'A-2026-0007',
        'name' => 'Anna Muster',
        'unternehmen' => 'Musterfirma GmbH',
        'email' => 'anna.muster@beispiel.at',
        'telefon' => '+43 660 1234567',
        'betreff' => 'Vorführung SafetyHub',
        'nachricht' => "Hallo,

wir interessieren uns für SafetyHub für 12 Mitarbeiter. Ist eine kurze Vorführung möglich?

Danke und liebe Grüße
Anna Muster",
        'produkt' => 'SafetyHub',
        'quelle' => 'Website',
        'link' => 'https://weitblick.at/admincenter/',
    ];

    /**
     * @return array<string, array{name: string, description: string, subject: string, body: string, placeholders: array<string, string>, sample: array<string, string>}>
     */
    public static function registry(): array
    {
        return [
            'license_key' => [
                'name' => 'Lizenzschlüssel',
                'description' => 'Geht an den Lizenznehmer, wenn eine Lizenz vergeben, neu ausgestellt oder übertragen wird.',
                'subject' => 'Ihr Lizenzschlüssel für {{produkt}}',
                'body' => "Guten Tag,\n\n"
                    . "hier ist Ihr Lizenzschlüssel für **{{produkt}}**.\n\n"
                    . "[[box]]\nE-Mail-Adresse: {{email}}\nLizenzschlüssel: {{lizenzschluessel}}\nEdition: {{edition}}\nGültig bis: {{gueltig_bis}}\nKunde: {{kunde}}\n[[/box]]\n\n"
                    . "So aktivieren Sie die Lizenz: Öffnen Sie {{produkt}}, gehen Sie auf „Lizenz“ und geben Sie diese E-Mail-Adresse und den Schlüssel ein.\n\n"
                    . "Der Schlüssel gilt nur zusammen mit dieser E-Mail-Adresse. Bitte geben Sie ihn nicht weiter.\n\n"
                    . "Freundliche Grüße\n{{firma}}",
                'placeholders' => [
                    'produkt' => 'Produktname, z. B. SafetyHub',
                    'email' => 'E-Mail-Adresse des Lizenznehmers',
                    'lizenzschluessel' => 'der Lizenzschlüssel',
                    'edition' => 'Edition, z. B. STANDARD',
                    'gueltig_bis' => 'Ablaufdatum oder „unbefristet“',
                    'kunde' => 'Kundenname',
                ],
                'sample' => [
                    'produkt' => 'SafetyHub',
                    'email' => 'anna.muster@beispiel.at',
                    'lizenzschluessel' => 'WB-7KQ2P-M4X9A-T3H8R-B6N1C',
                    'edition' => 'STANDARD',
                    'gueltig_bis' => '31.12.2027',
                    'kunde' => 'Musterfirma GmbH',
                ],
            ],
            'inquiry_notify' => [
                'name' => 'Anfrage: Benachrichtigung ans Team',
                'description' => 'Geht an WEITBLICK, sobald eine neue Anfrage eingeht (Website-Formular, Postfach oder manuell erfasst).',
                'subject' => 'Neue Anfrage {{nummer}}: {{betreff}}',
                'body' => "Es ist eine neue Anfrage eingegangen.\n\n"
                    . "[[box]]\nNummer: {{nummer}}\nVon: {{name}}\nUnternehmen: {{unternehmen}}\nE-Mail: {{email}}\nTelefon: {{telefon}}\nProdukt: {{produkt}}\nQuelle: {{quelle}}\n[[/box]]\n\n"
                    . "**{{betreff}}**\n\n{{nachricht}}\n\n"
                    . "[[button Anfrage öffnen | {{link}}]]",
                'placeholders' => self::INQUIRY_PLACEHOLDERS + ['link' => 'Link zur Anfrage im Admincenter'],
                'sample' => self::INQUIRY_SAMPLE,
            ],
            'inquiry_confirmation' => [
                'name' => 'Anfrage: Eingangsbestätigung',
                'description' => 'Geht automatisch an den Absender einer neuen Anfrage (abschaltbar unter Anfragen → Einstellungen).',
                'subject' => 'Ihre Anfrage bei {{firma}} [{{nummer}}]',
                'body' => "Guten Tag {{name}},\n\n"
                    . "vielen Dank für Ihre Anfrage. Wir haben sie erhalten und melden uns so bald wie möglich bei Ihnen.\n\n"
                    . "[[box]]\nAnfragenummer: {{nummer}}\nBetreff: {{betreff}}\n[[/box]]\n\n"
                    . "Ihre Nachricht:\n{{nachricht}}\n\n"
                    . "Freundliche Grüße\n{{firma}}",
                'placeholders' => self::INQUIRY_PLACEHOLDERS,
                'sample' => self::INQUIRY_SAMPLE,
            ],
            'quote_send' => [
                'name' => 'Angebot: Versand an den Kunden',
                'description' => 'Geht mit dem Angebot als PDF-Anhang an den Kunden. Über die Schaltfläche kann er das Angebot online ansehen und annehmen.',
                'subject' => 'Ihr Angebot {{nummer}}: {{titel}}',
                'body' => "Guten Tag,\n\n"
                    . "vielen Dank für Ihr Interesse. Im Anhang finden Sie unser Angebot **{{titel}}**.\n\n"
                    . "[[box]]\nAngebot: {{nummer}}\nGesamtbetrag: {{betrag}}\nGültig bis: {{gueltig_bis}}\n[[/box]]\n\n"
                    . "Sie können das Angebot auch online ansehen und mit einem Klick annehmen:\n\n"
                    . "[[button Angebot ansehen und annehmen | {{link}}]]\n\n"
                    . "Bei Fragen antworten Sie einfach auf diese E-Mail.\n\n"
                    . "Freundliche Grüße\n{{firma}}",
                'placeholders' => self::QUOTE_PLACEHOLDERS,
                'sample' => self::QUOTE_SAMPLE,
            ],
            'quote_decided' => [
                'name' => 'Angebot: Kunde hat entschieden',
                'description' => 'Geht ans Team, wenn ein Kunde ein Angebot online annimmt oder ablehnt. Beim Annehmen wird automatisch ein Auftrag angelegt.',
                'subject' => 'Angebot {{nummer}} {{entscheidung}}: {{titel}}',
                'body' => "Der Kunde hat das Angebot **{{nummer}}** online **{{entscheidung}}**.\n\n"
                    . "[[box]]\nAngebot: {{nummer}}\nTitel: {{titel}}\nKunde: {{empfaenger}}\nGesamtbetrag: {{betrag}}\nBemerkung: {{bemerkung}}\n[[/box]]\n\n"
                    . "[[button Angebot öffnen | {{admin_link}}]]",
                'placeholders' => self::QUOTE_PLACEHOLDERS + ['entscheidung' => '„angenommen“ oder „abgelehnt“', 'bemerkung' => 'Bemerkung des Kunden', 'admin_link' => 'Link zum Angebot im Admincenter'],
                'sample' => self::QUOTE_SAMPLE + ['entscheidung' => 'angenommen', 'bemerkung' => 'Bitte Start im Jänner', 'admin_link' => 'https://weitblick.at/admincenter/'],
            ],
            'inquiry_reply' => [
                'name' => 'Anfrage: Antwort',
                'description' => 'Rahmen für Antworten, die direkt aus einer Anfrage im Admincenter geschrieben werden. {{antwort}} ist der geschriebene Text.',
                'subject' => 'Re: {{betreff}} [{{nummer}}]',
                'body' => "{{antwort}}\n\n"
                    . "Freundliche Grüße\n{{firma}}\n\n"
                    . "Bitte lassen Sie die Anfragenummer {{nummer}} im Betreff, wenn Sie antworten.",
                'placeholders' => self::INQUIRY_PLACEHOLDERS + ['antwort' => 'Ihr Antworttext aus dem Admincenter'],
                'sample' => self::INQUIRY_SAMPLE + ['antwort' => "Guten Tag Frau Muster,\n\ndanke für Ihr Interesse an SafetyHub. Gerne zeigen wir Ihnen das Programm in einem kurzen Online-Termin. Passt Ihnen Donnerstag um 10 Uhr?"],
            ],
            'jarvis_briefing' => [
                'name' => 'JARVIS: Tagesbriefing',
                'description' => 'Geht jeden Morgen an die Adresse unter JARVIS → Einstellungen: was heute ansteht, aus den Daten des Admincenters.',
                'subject' => 'Briefing {{datum}}: {{anzahl}} Punkte',
                'body' => "Guten Morgen,\n\n{{zusammenfassung}}\n\n{{briefing}}\n\n[[button Im Admincenter öffnen | {{link}}]]",
                'placeholders' => ['zusammenfassung' => 'ein Satz, was heute ansteht', 'briefing' => 'die Punkte nach Bereichen', 'anzahl' => 'Anzahl der Punkte', 'link' => 'Link zur JARVIS-Seite im Admincenter'],
                'sample' => ['zusammenfassung' => 'Heute: 2 Termine, 1 neue Anfrage, 1 Angebot läuft ab.', 'briefing' => "**Termine heute**\n• 10:00–11:00 Vorführung SafetyHub – Teams\n• 14:00–15:00 Bauhof Testdorf\n\n**Anfragen**\n• A-2026-0012 · ELINA testen (Herr Gruber) – neu\n\n**Angebote**\n• AN-2026-0004 · SafetyHub für Bauhof – gültig bis 28.11. – nachfassen", 'anzahl' => '4', 'link' => 'https://weitblick.at/admincenter/'],
            ],
            'ticket_notify' => [
                'name' => 'Ticket: Benachrichtigung ans Team',
                'description' => 'Geht an WEITBLICK, sobald ein System (ELINA, JARVIS, SafetyHub, Website …) ein Ticket meldet oder jemand eines erfasst. Empfänger stehen unter Tickets → Systeme.',
                'subject' => '[{{prioritaet}}] Ticket {{nummer}} von {{system}}: {{titel}}',
                'body' => "Es ist ein neues Ticket eingegangen.\n\n"
                    . "[[box]]\nNummer: {{nummer}}\nSystem: {{system}}\nPriorität: {{prioritaet}}\nArt: {{art}}\nGemeldet von: {{melder}}\nE-Mail: {{email}}\nKunde: {{kunde}}\n[[/box]]\n\n"
                    . "**{{titel}}**\n\n{{beschreibung}}\n\n{{kontext}}\n\n"
                    . "[[button Ticket öffnen | {{link}}]]",
                'placeholders' => self::TICKET_PLACEHOLDERS,
                'sample' => self::TICKET_SAMPLE,
            ],
            'ticket_assigned' => [
                'name' => 'Ticket: Zugewiesen',
                'description' => 'Geht an die Person, der jemand anderer ein Ticket zuweist.',
                'subject' => 'Ticket {{nummer}} ist dir zugewiesen: {{titel}}',
                'body' => "{{zugewiesen_von}} hat dir das Ticket **{{nummer}}** zugewiesen.\n\n"
                    . "[[box]]\nSystem: {{system}}\nPriorität: {{prioritaet}}\nStatus: {{status}}\nGemeldet von: {{melder}}\n[[/box]]\n\n"
                    . "**{{titel}}**\n\n{{beschreibung}}\n\n"
                    . "[[button Ticket öffnen | {{link}}]]",
                'placeholders' => self::TICKET_PLACEHOLDERS + ['zugewiesen_von' => 'wer das Ticket zugewiesen hat'],
                'sample' => self::TICKET_SAMPLE + ['zugewiesen_von' => 'Andreas Huber'],
            ],
            'ticket_reply' => [
                'name' => 'Ticket: Antwort',
                'description' => 'Rahmen für Antworten auf ein Ticket an den Melder. {{antwort}} ist der geschriebene Text. Das meldende System sieht die Antwort zusätzlich über die Schnittstelle.',
                'subject' => 'Re: {{titel}} [{{nummer}}]',
                'body' => "{{antwort}}\n\n"
                    . "Freundliche Grüße\n{{firma}}\n\n"
                    . "Ticket {{nummer}} · Status: {{status}}",
                'placeholders' => self::TICKET_PLACEHOLDERS + ['antwort' => 'Ihr Antworttext aus dem Admincenter'],
                'sample' => self::TICKET_SAMPLE + ['antwort' => "Guten Tag Herr Gruber,\n\nder Fehler ist behoben. Bitte ELINA einmal neu starten, dann klappt der Export wieder."],
            ],
            'update_announce' => [
                'name' => 'Update: Ankündigung an Lizenznehmer',
                'description' => 'Geht unter Updates → Version → „Ankündigung per E-Mail senden“ an alle aktiven Lizenznehmer des Produkts.',
                'subject' => 'Update {{produkt}} {{version}}: {{titel}}',
                'body' => "Guten Tag,\n\n"
                    . "für **{{produkt}}** gibt es eine neue Version.\n\n"
                    . "[[box]]\nVersion: {{version}}\nArt: {{art}}\nDringlichkeit: {{dringlichkeit}}\nVerfügbar: {{verfuegbar}}\n[[/box]]\n\n"
                    . "**Was ist neu?**\n\n{{aenderungen}}\n\n"
                    . "Das Update wird Ihnen direkt in {{produkt}} angezeigt und kann dort mit einem Klick installiert werden. Ihre Daten und Einstellungen bleiben erhalten.\n\n"
                    . "Freundliche Grüße\n{{firma}}",
                'placeholders' => [
                    'produkt' => 'Produktname, z. B. SafetyHub',
                    'version' => 'neue Version, z. B. 1.4.0',
                    'titel' => 'Titel des Updates',
                    'aenderungen' => 'Text „Was ist neu?“ aus dem Update',
                    'verfuegbar' => '„ab sofort“, „ab 01.12.2026, 18:00 Uhr“ oder „in Kürze“',
                    'art' => 'Korrektur, Neue Funktion oder Hauptversion',
                    'dringlichkeit' => 'Normal, Wichtig oder Sicherheitsupdate',
                    'kunde' => 'Kundenname',
                ],
                'sample' => [
                    'produkt' => 'SafetyHub',
                    'version' => '1.4.0',
                    'titel' => 'Neue Funktion: Unterweisungen per QR-Code',
                    'aenderungen' => "• Unterweisungen können per QR-Code bestätigt werden\n• Schnellere Suche in Arbeitsmitteln\n• Kleinere Korrekturen",
                    'verfuegbar' => 'ab 01.12.2026, 18:00 Uhr',
                    'art' => 'Neue Funktion',
                    'dringlichkeit' => 'Normal',
                    'kunde' => 'Musterfirma GmbH',
                ],
            ],
        ];
    }

    /** @return array{subject: string, body: string, custom: bool} */
    public static function get(string $key): array
    {
        $def = self::registry()[$key] ?? null;
        if ($def === null) {
            throw new \InvalidArgumentException("Unbekannte E-Mail-Vorlage: $key");
        }
        $row = Db::one('SELECT subject, body FROM email_templates WHERE template_key = ?', [$key]);
        if ($row !== null) {
            return ['subject' => (string) $row['subject'], 'body' => (string) $row['body'], 'custom' => true];
        }
        return ['subject' => $def['subject'], 'body' => $def['body'], 'custom' => false];
    }

    public static function save(string $key, string $subject, string $body, ?int $userId): void
    {
        if (!isset(self::registry()[$key])) {
            throw new \InvalidArgumentException("Unbekannte E-Mail-Vorlage: $key");
        }
        Db::run(
            'INSERT INTO email_templates (template_key, subject, body, updated_at, updated_by) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE subject = VALUES(subject), body = VALUES(body), updated_at = VALUES(updated_at), updated_by = VALUES(updated_by)',
            [$key, $subject, $body, Db::now(), $userId]
        );
    }

    public static function reset(string $key): void
    {
        Db::run('DELETE FROM email_templates WHERE template_key = ?', [$key]);
    }

    /**
     * Fertige E-Mail für einen Anlass.
     * @param array<string, string> $vars
     * @return array{subject: string, text: string, html: string}
     */
    public static function render(string $key, array $vars, ?array $override = null): array
    {
        $tpl = $override ?? self::get($key);
        $vars += [
            'firma' => MailDesign::get('mail.brand_name'),
            'datum' => date('d.m.Y'),
        ];
        $subject = self::fill($tpl['subject'], $vars);
        // Zeilenumbrüche im Betreff wären ein Header-Injection-Risiko
        $subject = trim(preg_replace('/[\r\n]+/', ' ', $subject) ?? '');
        $body = self::fill($tpl['body'], $vars);
        return [
            'subject' => $subject,
            'text' => EmailRenderer::text($body),
            'html' => EmailRenderer::html($subject, $body),
        ];
    }

    /** @param array<string, string> $vars */
    public static function fill(string $text, array $vars): string
    {
        return (string) preg_replace_callback('/\{\{\s*([a-z0-9_]+)\s*\}\}/i', static function (array $m) use ($vars): string {
            $k = strtolower($m[1]);
            // Werte dürfen selbst keine Steuer-Syntax einschleusen
            return array_key_exists($k, $vars) ? str_replace(['[[', ']]', '{{', '}}'], ['[ [', '] ]', '{ {', '} }'], (string) $vars[$k]) : $m[0];
        }, $text);
    }
}

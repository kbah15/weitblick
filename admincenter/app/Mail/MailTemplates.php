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

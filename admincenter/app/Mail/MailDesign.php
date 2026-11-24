<?php
declare(strict_types=1);

namespace Admincenter\Mail;

use Admincenter\Core\Config;
use Admincenter\Core\Settings;

/** Gestaltung aller E-Mails: Absender, Logo, Farben, Fußzeile. Gepflegt im E-Mail-Designer. */
final class MailDesign
{
    public const FIELDS = [
        'mail.brand_name' => 'WEITBLICK',
        'mail.from_name' => '',
        'mail.from_email' => '',
        'mail.reply_to' => '',
        'mail.logo_url' => '',
        'mail.color_primary' => '#0f4c75',
        'mail.color_background' => '#f4f6f8',
        'mail.footer' => "WEITBLICK\nwww.weitblick.at",
    ];

    public static function get(string $key): string
    {
        $default = self::FIELDS[$key] ?? '';
        // Absender fällt auf config.php zurück, damit 1.0.x-Installationen unverändert weitersenden
        if ($key === 'mail.from_name') {
            $default = (string) Config::get('mail.from_name', 'WEITBLICK');
        } elseif ($key === 'mail.from_email') {
            $default = (string) Config::get('mail.from', 'lizenz@weitblick.at');
        }
        return Settings::get($key, $default);
    }

    /** @return array<string, string> */
    public static function all(): array
    {
        $out = [];
        foreach (array_keys(self::FIELDS) as $k) {
            $out[$k] = self::get($k);
        }
        return $out;
    }

    public static function isColor(string $v): bool
    {
        return (bool) preg_match('/^#[0-9a-fA-F]{6}$/', $v);
    }
}

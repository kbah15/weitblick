<?php
declare(strict_types=1);

namespace Admincenter\Licensing;

use Admincenter\Core\Config;

/**
 * Lizenzschlüssel im Format WB-XXXXX-XXXXX-XXXXX-XXXXX (Crockford-Base32, ohne I, L, O, U).
 * 100 Bit Zufall. Gespeichert wird nur ein HMAC-SHA256 mit dem Pepper aus config.php.
 */
final class LicenseKey
{
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public static function generate(): string
    {
        $groups = [];
        for ($g = 0; $g < 4; $g++) {
            $chunk = '';
            for ($i = 0; $i < 5; $i++) {
                $chunk .= self::ALPHABET[random_int(0, 31)];
            }
            $groups[] = $chunk;
        }
        return 'WB-' . implode('-', $groups);
    }

    /** Eingaben tolerant machen: Kleinbuchstaben, Leerzeichen, O statt 0 usw. */
    public static function normalize(string $key): string
    {
        $k = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $key) ?? '');
        if (str_starts_with($k, 'WB')) {
            $k = substr($k, 2);
        }
        $k = strtr($k, ['O' => '0', 'I' => '1', 'L' => '1', 'U' => 'V']);
        if (strlen($k) !== 20) {
            return '';
        }
        return 'WB-' . implode('-', str_split($k, 5));
    }

    public static function hash(string $key): string
    {
        $pepper = (string) Config::get('license.key_pepper', '');
        if (strlen($pepper) < 32) {
            throw new \RuntimeException('license.key_pepper fehlt oder ist zu kurz (config.php).');
        }
        return hash_hmac('sha256', self::normalize($key), $pepper);
    }

    /** Anzeige im Admincenter, z. B. "WB-…-7KQ2P" */
    public static function hint(string $key): string
    {
        return 'WB-…-' . substr(self::normalize($key), -5);
    }
}

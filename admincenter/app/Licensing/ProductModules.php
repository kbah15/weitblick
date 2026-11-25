<?php
declare(strict_types=1);

namespace Admincenter\Licensing;

use Admincenter\Core\Db;

/**
 * Module eines Produkts (ab 1.6.0), z. B. SafetyHub = Basic + 8 Module.
 * Katalog am Produkt: eine Zeile je Modul "CODE = Name". Ein Lizenzpaket schaltet eine Auswahl davon frei;
 * die Codes stehen in der signierten Bescheinigung (Feld "modules"), das Produkt schaltet danach frei.
 * Produkte ohne Katalog bekommen kein Feld "modules" (Verhalten wie bis 1.5.0).
 */
final class ProductModules
{
    /** @return array<string, string> Code => Name */
    public static function parse(?string $catalog): array
    {
        $out = [];
        foreach (preg_split('/\R/', (string) $catalog) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            [$code, $name] = array_pad(array_map('trim', explode('=', $line, 2)), 2, '');
            $code = strtoupper((string) preg_replace('/[^A-Za-z0-9_-]/', '', $code));
            if ($code !== '') {
                $out[$code] = $name !== '' ? $name : $code;
            }
        }
        return $out;
    }

    /** Katalog prüfen und in Normalform bringen. */
    public static function normalizeCatalog(string $text): string
    {
        $lines = [];
        foreach (self::parse($text) as $code => $name) {
            if (strlen($code) > 30) {
                throw new LicenseException("Modulcode $code ist zu lang (höchstens 30 Zeichen).");
            }
            $lines[] = "$code = $name";
        }
        if (count($lines) > 30) {
            throw new LicenseException('Höchstens 30 Module je Produkt.');
        }
        return implode("\n", $lines);
    }

    /** @return array<string, string> */
    public static function forProduct(int $productId): array
    {
        return self::parse((string) Db::value('SELECT modules FROM products WHERE id = ?', [$productId]));
    }

    /**
     * Auswahl gegen den Katalog prüfen.
     * @param list<string> $selected
     * @return list<string>
     */
    public static function clean(int $productId, array $selected): array
    {
        $catalog = self::forProduct($productId);
        $out = [];
        foreach ($selected as $code) {
            $code = strtoupper(trim((string) $code));
            if ($code === '') {
                continue;
            }
            if (!isset($catalog[$code])) {
                throw new LicenseException("Modul $code gibt es für dieses Produkt nicht.");
            }
            $out[$code] = true;
        }
        // Reihenfolge wie im Katalog
        return array_values(array_filter(array_keys($catalog), static fn ($c) => isset($out[$c])));
    }

    /** @return list<string> */
    public static function decode(?string $json): array
    {
        $d = json_decode((string) $json, true);
        return is_array($d) ? array_values(array_map('strval', $d)) : [];
    }

    public static function maxUsers(mixed $raw): ?int
    {
        if ($raw === null || $raw === '' || $raw === false) {
            return null;
        }
        $n = (int) $raw;
        if ($n < 1 || $n > 100000) {
            throw new LicenseException('Benutzerkonten: 1 bis 100000, leer = unbegrenzt.');
        }
        return $n;
    }
}

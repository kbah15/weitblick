<?php
declare(strict_types=1);

namespace Admincenter\Core;

/** Einstellungen, die im Admincenter selbst gepflegt werden (Tabelle `settings`). */
final class Settings
{
    /** @var array<string, string|null>|null */
    private static ?array $cache = null;

    public static function get(string $name, string $default = ''): string
    {
        if (self::$cache === null) {
            self::$cache = [];
            foreach (Db::all('SELECT name, value FROM settings') as $row) {
                self::$cache[(string) $row['name']] = $row['value'] === null ? null : (string) $row['value'];
            }
        }
        $v = self::$cache[$name] ?? null;
        return $v === null || $v === '' ? $default : $v;
    }

    public static function set(string $name, string $value): void
    {
        Db::run(
            'INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
            [$name, $value]
        );
        self::$cache = null;
    }

    public static function flush(): void
    {
        self::$cache = null;
    }
}

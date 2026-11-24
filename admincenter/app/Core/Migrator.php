<?php
declare(strict_types=1);

namespace Admincenter\Core;

/**
 * Spielt SQL-Dateien aus /migrations der Reihe nach ein.
 * Jede Datei läuft genau einmal; der Stand steht in der Tabelle `migrations`.
 */
final class Migrator
{
    public static function dir(): string
    {
        return AC_ROOT . '/migrations';
    }

    /** @return list<string> */
    public static function all(): array
    {
        $files = glob(self::dir() . '/*.sql') ?: [];
        sort($files);
        return array_map('basename', $files);
    }

    /** @return list<string> */
    public static function applied(): array
    {
        Db::pdo()->exec('CREATE TABLE IF NOT EXISTS migrations (
            name VARCHAR(190) NOT NULL PRIMARY KEY,
            applied_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        return array_map('strval', array_column(Db::all('SELECT name FROM migrations ORDER BY name'), 'name'));
    }

    /** @return list<string> */
    public static function pending(): array
    {
        return array_values(array_diff(self::all(), self::applied()));
    }

    /** @return list<string> eingespielte Migrationen */
    public static function migrate(): array
    {
        $done = [];
        foreach (self::pending() as $name) {
            $sql = (string) file_get_contents(self::dir() . '/' . $name);
            foreach (self::split($sql) as $statement) {
                Db::pdo()->exec($statement);
            }
            Db::insert('migrations', ['name' => $name, 'applied_at' => Db::now()]);
            $done[] = $name;
        }
        return $done;
    }

    /** @return list<string> */
    private static function split(string $sql): array
    {
        $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
        return array_values(array_filter(array_map('trim', explode(';', $sql)), static fn ($s) => $s !== ''));
    }
}

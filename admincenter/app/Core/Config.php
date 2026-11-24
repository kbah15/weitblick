<?php
declare(strict_types=1);

namespace Admincenter\Core;

final class Config
{
    /** @var array<string, mixed> */
    private static array $data = [];
    private static bool $loaded = false;

    public static function load(string $file): void
    {
        if (is_file($file)) {
            $data = require $file;
            self::$data = is_array($data) ? $data : [];
            self::$loaded = true;
        }
    }

    /** @param array<string, mixed> $data */
    public static function set(array $data): void
    {
        self::$data = $data;
        self::$loaded = true;
    }

    public static function isLoaded(): bool
    {
        return self::$loaded;
    }

    /** Punkt-Notation: Config::get('db.host') */
    public static function get(string $key, mixed $default = null): mixed
    {
        $value = self::$data;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }
        return $value;
    }
}

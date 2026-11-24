<?php
declare(strict_types=1);

namespace Admincenter\Core;

/** Einfache Begrenzung fehlgeschlagener Versuche je IP (Anmeldung, Lizenz-API). */
final class RateLimit
{
    public static function tooMany(string $scope, string $ip, int $max, int $minutes): bool
    {
        $since = gmdate('Y-m-d H:i:s', time() - $minutes * 60);
        $count = (int) Db::value(
            'SELECT COUNT(*) FROM login_attempts WHERE scope = ? AND ip = ? AND created_at >= ?',
            [$scope, $ip, $since]
        );
        return $count >= $max;
    }

    public static function hit(string $scope, string $ip): void
    {
        Db::insert('login_attempts', ['scope' => $scope, 'ip' => $ip, 'created_at' => Db::now()]);
        // Aufräumen: Einträge älter als 1 Tag
        if (random_int(1, 50) === 1) {
            Db::run('DELETE FROM login_attempts WHERE created_at < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
        }
    }

    public static function clear(string $scope, string $ip): void
    {
        Db::run('DELETE FROM login_attempts WHERE scope = ? AND ip = ?', [$scope, $ip]);
    }
}

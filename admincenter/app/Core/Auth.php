<?php
declare(strict_types=1);

namespace Admincenter\Core;

final class Auth
{
    public const ROLES = ['admin' => 'Administrator', 'staff' => 'Mitarbeiter', 'viewer' => 'Nur lesen'];

    /** @var array<string, mixed>|null */
    private static ?array $user = null;
    private static bool $loaded = false;

    /** @return array<string, mixed>|null */
    public static function user(): ?array
    {
        if (!self::$loaded) {
            self::$loaded = true;
            $id = (int) ($_SESSION['user_id'] ?? 0);
            if ($id > 0 && !empty($_SESSION['mfa_ok'])) {
                self::$user = Db::one('SELECT * FROM users WHERE id = ? AND active = 1', [$id]);
            }
        }
        return self::$user;
    }

    public static function id(): ?int
    {
        $u = self::user();
        return $u ? (int) $u['id'] : null;
    }

    public static function can(string $minRole): bool
    {
        $order = ['viewer' => 1, 'staff' => 2, 'admin' => 3];
        $u = self::user();
        return $u !== null && ($order[(string) $u['role']] ?? 0) >= ($order[$minRole] ?? 99);
    }

    public static function require(string $minRole = 'viewer'): void
    {
        if (self::user() === null) {
            Http::redirect('/anmelden');
        }
        if (!self::can($minRole)) {
            http_response_code(403);
            exit('Keine Berechtigung für diesen Bereich.');
        }
    }

    /**
     * Schritt 1: E-Mail + Passwort.
     * @return 'ok'|'mfa'|'fail'|'locked'
     */
    public static function attempt(string $email, string $password): string
    {
        $ip = Http::ip();
        if (RateLimit::tooMany('login', $ip, 10, 15)) {
            return 'locked';
        }
        $u = Db::one('SELECT * FROM users WHERE email = ? AND active = 1', [mb_strtolower($email)]);
        if ($u === null || !password_verify($password, (string) $u['password_hash'])) {
            RateLimit::hit('login', $ip);
            return 'fail';
        }
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $u['id'];
        if (!empty($u['totp_secret'])) {
            $_SESSION['mfa_ok'] = false;
            return 'mfa';
        }
        self::complete((int) $u['id']);
        return 'ok';
    }

    /** Schritt 2: Zwei-Faktor-Code. */
    public static function attemptMfa(string $code): bool
    {
        $ip = Http::ip();
        $id = (int) ($_SESSION['user_id'] ?? 0);
        if ($id === 0 || RateLimit::tooMany('login', $ip, 10, 15)) {
            return false;
        }
        $u = Db::one('SELECT * FROM users WHERE id = ? AND active = 1', [$id]);
        if ($u === null || empty($u['totp_secret']) || !Totp::verify((string) $u['totp_secret'], $code)) {
            RateLimit::hit('login', $ip);
            return false;
        }
        self::complete($id);
        return true;
    }

    private static function complete(int $id): void
    {
        session_regenerate_id(true);
        $_SESSION['user_id'] = $id;
        $_SESSION['mfa_ok'] = true;
        self::$loaded = false;
        RateLimit::clear('login', Http::ip());
        Db::run('UPDATE users SET last_login_at = ? WHERE id = ?', [Db::now(), $id]);
        Audit::log('anmeldung', 'user', $id);
    }

    public static function logout(): void
    {
        $_SESSION = [];
        session_regenerate_id(true);
        self::$user = null;
    }

    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }
}

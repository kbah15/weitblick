<?php
declare(strict_types=1);

namespace Admincenter\Pages;

use Admincenter\Core\Audit;
use Admincenter\Core\Auth;
use Admincenter\Core\Config;
use Admincenter\Core\Db;
use Admincenter\Core\Http;
use Admincenter\Core\Migrator;
use Admincenter\Core\Session;
use Admincenter\Core\View;
use Admincenter\Licensing\Signer;

/** Ersteinrichtung: Datenbank anlegen und ersten Administrator erstellen. */
final class Setup
{
    public static function configReady(): bool
    {
        return Config::isLoaded()
            && (string) Config::get('db.name', '') !== ''
            && strlen((string) Config::get('license.key_pepper', '')) >= 32
            && (string) Config::get('license.signing_secret', '') !== ''
            && strlen((string) Config::get('setup_token', '')) >= 16;
    }

    public static function needed(): bool
    {
        try {
            $hasUsers = (int) Db::value("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'users'") > 0;
            return !$hasUsers || (int) Db::value('SELECT COUNT(*) FROM users') === 0;
        } catch (\PDOException $e) {
            error_log((string) $e);
            http_response_code(500);
            exit('Keine Verbindung zur Datenbank. Bitte Zugangsdaten in config/config.php prüfen.');
        }
    }

    public static function missingConfig(): void
    {
        $kp = Signer::generateKeypair();
        echo View::partial('setup_config', [
            'pepper' => bin2hex(random_bytes(32)),
            'signing' => $kp['secret'],
            'token' => bin2hex(random_bytes(12)),
        ]);
    }

    public static function handle(string $method): void
    {
        if (!self::needed()) {
            Http::redirect('/');
        }
        $error = '';
        if ($method === 'POST') {
            Session::checkCsrf();
            $token = Http::post('setup_token');
            $email = mb_strtolower(Http::post('email'));
            $name = Http::post('name');
            $pw = (string) ($_POST['password'] ?? '');
            if (!hash_equals((string) Config::get('setup_token'), $token)) {
                $error = 'Einrichtungs-Code stimmt nicht mit config.php überein.';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || $name === '') {
                $error = 'Bitte Name und gültige E-Mail-Adresse angeben.';
            } elseif (strlen($pw) < 12) {
                $error = 'Das Passwort braucht mindestens 12 Zeichen.';
            } else {
                Migrator::migrate();
                $id = Db::insert('users', [
                    'email' => $email,
                    'name' => $name,
                    'password_hash' => Auth::hashPassword($pw),
                    'role' => 'admin',
                    'created_at' => Db::now(),
                ]);
                Audit::log('einrichtung_abgeschlossen', 'user', $id, $email);
                Session::flash('ok', 'Einrichtung abgeschlossen. Bitte anmelden und danach unter „Mein Konto“ die Zwei-Faktor-Anmeldung einschalten.');
                Http::redirect('/anmelden');
            }
        }
        echo View::partial('setup', ['error' => $error, 'pending' => Migrator::pending()]);
    }
}

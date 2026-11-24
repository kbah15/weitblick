<?php
declare(strict_types=1);

namespace Admincenter\Modules\System;

use Admincenter\Core\Audit;
use Admincenter\Core\Auth;
use Admincenter\Core\Db;
use Admincenter\Core\Http;
use Admincenter\Core\Migrator;
use Admincenter\Core\Module;
use Admincenter\Core\Router;
use Admincenter\Core\Session;
use Admincenter\Core\Totp;
use Admincenter\Core\View;
use Admincenter\Licensing\Signer;

/** Protokoll, Benutzer, Mein Konto (Passwort, Zwei-Faktor), System & Update. */
final class SystemModule implements Module
{
    public function menu(): array
    {
        return [
            ['label' => 'Protokoll', 'path' => '/protokoll', 'order' => 80, 'role' => 'staff'],
            ['label' => 'Benutzer', 'path' => '/benutzer', 'order' => 85, 'role' => 'admin'],
            ['label' => 'System & Update', 'path' => '/system', 'order' => 90, 'role' => 'admin'],
        ];
    }

    public function routes(Router $router): void
    {
        $router->get('/protokoll', function (): void {
            Auth::require('staff');
            $page = max(1, (int) Http::query('seite', '1'));
            $rows = Db::all(
                'SELECT a.*, u.name AS user_name FROM audit_log a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.id DESC LIMIT 100 OFFSET ' . (($page - 1) * 100)
            );
            View::render('system/audit', ['rows' => $rows, 'page' => $page], 'Protokoll');
        });

        $router->get('/system', function (): void {
            Auth::require('admin');
            View::render('system/index', [
                'version' => AC_VERSION,
                'php' => PHP_VERSION,
                'db' => (string) Db::value('SELECT VERSION()'),
                'applied' => Migrator::applied(),
                'pending' => Migrator::pending(),
                'publicKey' => Signer::publicKey(),
            ], 'System & Update');
        });

        $router->post('/system/migrieren', function (): void {
            Auth::require('admin');
            $done = Migrator::migrate();
            foreach ($done as $name) {
                Audit::log('migration', null, null, $name);
            }
            Session::flash('ok', $done === [] ? 'Datenbank ist aktuell.' : 'Eingespielt: ' . implode(', ', $done));
            Http::redirect('/system');
        });

        // Benutzerverwaltung
        $router->get('/benutzer', function (): void {
            Auth::require('admin');
            View::render('system/users', ['rows' => Db::all('SELECT * FROM users ORDER BY name')], 'Benutzer');
        });

        $router->post('/benutzer', function (): void {
            Auth::require('admin');
            $email = mb_strtolower(Http::post('email'));
            $name = Http::post('name');
            $role = Http::post('role');
            $pw = (string) ($_POST['password'] ?? '');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $name === '' || !isset(Auth::ROLES[$role])) {
                Session::flash('error', 'Bitte Name, gültige E-Mail und Rolle angeben.');
            } elseif (strlen($pw) < 12) {
                Session::flash('error', 'Das Passwort braucht mindestens 12 Zeichen.');
            } elseif (Db::value('SELECT id FROM users WHERE email = ?', [$email]) !== null) {
                Session::flash('error', 'Diese E-Mail-Adresse gibt es schon.');
            } else {
                $id = Db::insert('users', [
                    'email' => $email,
                    'name' => $name,
                    'role' => $role,
                    'password_hash' => Auth::hashPassword($pw),
                    'created_at' => Db::now(),
                ]);
                Audit::log('benutzer_angelegt', 'user', $id, "$email ($role)");
                Session::flash('ok', 'Benutzer angelegt.');
            }
            Http::redirect('/benutzer');
        });

        $router->post('/benutzer/{id}/aktiv', function (int $id): void {
            Auth::require('admin');
            if ($id === Auth::id()) {
                Session::flash('error', 'Das eigene Konto kann nicht gesperrt werden.');
            } else {
                $u = Db::one('SELECT * FROM users WHERE id = ?', [$id]);
                if ($u !== null) {
                    $active = (int) $u['active'] === 1 ? 0 : 1;
                    Db::run('UPDATE users SET active = ? WHERE id = ?', [$active, $id]);
                    Audit::log($active ? 'benutzer_entsperrt' : 'benutzer_gesperrt', 'user', $id, (string) $u['email']);
                }
            }
            Http::redirect('/benutzer');
        });

        // Mein Konto
        $router->get('/konto', function (): void {
            Auth::require('viewer');
            $secret = $_SESSION['totp_setup'] ?? null;
            View::render('system/account', [
                'user' => Auth::user(),
                'setupSecret' => $secret,
                'setupUri' => $secret ? Totp::uri((string) $secret, (string) Auth::user()['email']) : null,
            ], 'Mein Konto');
        });

        $router->post('/konto/passwort', function (): void {
            Auth::require('viewer');
            $u = Auth::user();
            $new = (string) ($_POST['new'] ?? '');
            if (!password_verify((string) ($_POST['current'] ?? ''), (string) $u['password_hash'])) {
                Session::flash('error', 'Aktuelles Passwort stimmt nicht.');
            } elseif (strlen($new) < 12) {
                Session::flash('error', 'Das neue Passwort braucht mindestens 12 Zeichen.');
            } else {
                Db::run('UPDATE users SET password_hash = ? WHERE id = ?', [Auth::hashPassword($new), $u['id']]);
                Audit::log('passwort_geaendert', 'user', (int) $u['id']);
                Session::flash('ok', 'Passwort geändert.');
            }
            Http::redirect('/konto');
        });

        $router->post('/konto/2fa/start', function (): void {
            Auth::require('viewer');
            $_SESSION['totp_setup'] = Totp::newSecret();
            Http::redirect('/konto');
        });

        $router->post('/konto/2fa/bestaetigen', function (): void {
            Auth::require('viewer');
            $secret = (string) ($_SESSION['totp_setup'] ?? '');
            if ($secret !== '' && Totp::verify($secret, Http::post('code'))) {
                Db::run('UPDATE users SET totp_secret = ? WHERE id = ?', [$secret, Auth::id()]);
                unset($_SESSION['totp_setup']);
                Audit::log('2fa_eingeschaltet', 'user', Auth::id());
                Session::flash('ok', 'Zwei-Faktor-Anmeldung ist eingeschaltet.');
            } else {
                Session::flash('error', 'Code stimmt nicht. Bitte Uhrzeit am Handy prüfen und erneut versuchen.');
            }
            Http::redirect('/konto');
        });

        $router->post('/konto/2fa/aus', function (): void {
            Auth::require('viewer');
            $u = Auth::user();
            if (!password_verify((string) ($_POST['current'] ?? ''), (string) $u['password_hash'])) {
                Session::flash('error', 'Passwort stimmt nicht.');
            } else {
                Db::run('UPDATE users SET totp_secret = NULL WHERE id = ?', [$u['id']]);
                Audit::log('2fa_ausgeschaltet', 'user', (int) $u['id']);
                Session::flash('ok', 'Zwei-Faktor-Anmeldung ist ausgeschaltet.');
            }
            Http::redirect('/konto');
        });
    }
}

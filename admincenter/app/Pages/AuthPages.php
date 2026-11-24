<?php
declare(strict_types=1);

namespace Admincenter\Pages;

use Admincenter\Core\Auth;
use Admincenter\Core\Http;
use Admincenter\Core\Router;
use Admincenter\Core\Session;
use Admincenter\Core\View;

final class AuthPages
{
    public static function routes(Router $r): void
    {
        $r->get('/anmelden', static function (): void {
            if (Auth::user()) {
                Http::redirect('/');
            }
            echo View::partial('login', ['step' => 'password', 'error' => '', 'flash' => Session::takeFlash()]);
        });

        $r->post('/anmelden', static function (): void {
            $result = Auth::attempt(Http::post('email'), (string) ($_POST['password'] ?? ''));
            if ($result === 'ok') {
                Http::redirect('/');
            }
            if ($result === 'mfa') {
                Http::redirect('/anmelden/code');
            }
            $error = $result === 'locked'
                ? 'Zu viele Fehlversuche. Bitte in 15 Minuten erneut versuchen.'
                : 'E-Mail oder Passwort falsch.';
            echo View::partial('login', ['step' => 'password', 'error' => $error, 'flash' => []]);
        });

        $r->get('/anmelden/code', static function (): void {
            if (empty($_SESSION['user_id'])) {
                Http::redirect('/anmelden');
            }
            echo View::partial('login', ['step' => 'code', 'error' => '', 'flash' => []]);
        });

        $r->post('/anmelden/code', static function (): void {
            if (Auth::attemptMfa(Http::post('code'))) {
                Http::redirect('/');
            }
            echo View::partial('login', ['step' => 'code', 'error' => 'Code ungültig oder abgelaufen.', 'flash' => []]);
        });

        $r->post('/abmelden', static function (): void {
            Auth::logout();
            Http::redirect('/anmelden');
        });
    }
}

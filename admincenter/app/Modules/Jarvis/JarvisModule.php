<?php
declare(strict_types=1);

namespace Admincenter\Modules\Jarvis;

use Admincenter\Core\Audit;
use Admincenter\Core\Auth;
use Admincenter\Core\Http;
use Admincenter\Core\Module;
use Admincenter\Core\Router;
use Admincenter\Core\Session;
use Admincenter\Core\Settings;
use Admincenter\Core\View;
use Admincenter\Jarvis\Briefing;
use Admincenter\Jarvis\JarvisException;
use Admincenter\Jarvis\JarvisService as J;

/** JARVIS: Tagesbriefing, Suche, Vorschläge vom JARVIS-Dienst. JARVIS schlägt vor, ein Mensch entscheidet. */
final class JarvisModule implements Module
{
    public function menu(): array
    {
        return [['label' => 'JARVIS', 'path' => '/jarvis', 'order' => 5, 'role' => 'viewer']];
    }

    public function routes(Router $router): void
    {
        $router->get('/jarvis', function (): void {
            Auth::require('viewer');
            $q = Http::query('q');
            View::render('jarvis/index', [
                'briefing' => Briefing::build(),
                'open' => J::suggestions('open'),
                'decided' => J::suggestions('decided', 10),
                'q' => $q,
                'results' => J::search($q, 8),
                'jarvisUrl' => self::jarvisUrl(),
                'connected' => J::hasToken(),
                'lastAccess' => Settings::get('jarvis.last_access'),
            ], 'JARVIS');
        });

        $router->post('/jarvis/vorschlag/{id}/uebernehmen', function (int $id): void {
            Auth::require('staff');
            try {
                $path = J::accept($id, Auth::id());
            } catch (JarvisException $e) {
                Session::flash('error', $e->getMessage());
                Http::redirect('/jarvis');
            }
            Session::flash('ok', str_contains($path, 'vorschlag=')
                ? 'Entwurf übernommen. Er steht jetzt im Antwortfeld – prüfen, anpassen und erst dann senden.'
                : 'Notiz übernommen.');
            Http::redirect($path);
        });

        $router->post('/jarvis/vorschlag/{id}/verwerfen', function (int $id): void {
            Auth::require('staff');
            try {
                J::dismiss($id, Auth::id());
                Session::flash('ok', 'Vorschlag verworfen.');
            } catch (JarvisException $e) {
                Session::flash('error', $e->getMessage());
            }
            Http::redirect('/jarvis');
        });

        $router->get('/jarvis/einstellungen', function (): void {
            Auth::require('admin');
            $this->settings(null);
        });

        $router->post('/jarvis/einstellungen', function (): void {
            Auth::require('admin');
            $url = trim(Http::post('url'));
            $email = trim(Http::post('briefing_email'));
            $hour = max(0, min(23, (int) Http::post('briefing_hour', '7')));
            $enabled = Http::post('briefing_enabled') === '1';
            if ($url !== '' && !preg_match('#^https?://[^\s<>"]+$#i', $url)) {
                Session::flash('error', 'Die JARVIS-Adresse muss mit http:// oder https:// beginnen.');
                Http::redirect('/jarvis/einstellungen');
            }
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                Session::flash('error', 'Die E-Mail-Adresse für das Briefing ist ungültig.');
                Http::redirect('/jarvis/einstellungen');
            }
            if ($enabled && $email === '') {
                Session::flash('error', 'Für das tägliche Briefing bitte eine E-Mail-Adresse angeben.');
                Http::redirect('/jarvis/einstellungen');
            }
            Settings::set('jarvis.url', $url);
            Settings::set('jarvis.briefing_email', $email);
            Settings::set('jarvis.briefing_hour', (string) $hour);
            Settings::set('jarvis.briefing_enabled', $enabled ? '1' : '0');
            Audit::log('jarvis_einstellungen');
            Session::flash('ok', 'Einstellungen gespeichert.');
            Http::redirect('/jarvis/einstellungen');
        });

        $router->post('/jarvis/schluessel', function (): void {
            Auth::require('admin');
            $this->settings(J::newToken());
        });

        $router->post('/jarvis/schluessel/widerrufen', function (): void {
            Auth::require('admin');
            J::revokeToken();
            Session::flash('ok', 'Schlüssel widerrufen. JARVIS hat keinen Zugriff mehr.');
            Http::redirect('/jarvis/einstellungen');
        });

        $router->post('/jarvis/briefing-test', function (): void {
            Auth::require('admin');
            $to = Settings::get('jarvis.briefing_email') ?: (string) (Auth::user()['email'] ?? '');
            try {
                $ok = J::sendBriefing($to);
                Session::flash($ok ? 'ok' : 'error', $ok ? "Briefing an $to gesendet." : 'Das Briefing konnte nicht gesendet werden. Bitte die Absender-Einstellungen im E-Mail-Designer prüfen.');
            } catch (JarvisException $e) {
                Session::flash('error', $e->getMessage());
            }
            Http::redirect('/jarvis/einstellungen');
        });
    }

    public static function jarvisUrl(): string
    {
        $u = Settings::get('jarvis.url');
        return preg_match('#^https?://#i', $u) ? $u : '';
    }

    private function settings(?string $newToken): void
    {
        View::render('jarvis/settings', [
            'newToken' => $newToken,
            'hasToken' => J::hasToken(),
            'tokenCreated' => Settings::get('jarvis.token_created'),
            'lastAccess' => Settings::get('jarvis.last_access'),
            'apiBase' => Http::absoluteUrl('/api/v1/jarvis/'),
            's' => [
                'url' => Settings::get('jarvis.url'),
                'briefing_email' => Settings::get('jarvis.briefing_email'),
                'briefing_hour' => Settings::get('jarvis.briefing_hour', '7'),
                'briefing_enabled' => Settings::get('jarvis.briefing_enabled'),
                'briefing_last' => Settings::get('jarvis.briefing_last'),
            ],
        ], 'JARVIS · Einstellungen');
    }
}

<?php
declare(strict_types=1);

namespace Admincenter\Modules\Email;

use Admincenter\Core\Audit;
use Admincenter\Core\Auth;
use Admincenter\Core\Http;
use Admincenter\Core\Mailer;
use Admincenter\Core\Module;
use Admincenter\Core\Router;
use Admincenter\Core\Session;
use Admincenter\Core\Settings;
use Admincenter\Core\View;
use Admincenter\Mail\MailDesign;
use Admincenter\Mail\MailTemplates;

/** E-Mail-Designer: Gestaltung aller Mails und Vorlagen je Anlass. */
final class EmailModule implements Module
{
    private const LOGO_TYPES = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];

    public function menu(): array
    {
        return [['label' => 'E-Mail-Designer', 'path' => '/emails', 'order' => 70, 'role' => 'admin']];
    }

    public function routes(Router $router): void
    {
        $router->get('/emails', function (): void {
            Auth::require('admin');
            $templates = [];
            foreach (MailTemplates::registry() as $key => $def) {
                $templates[$key] = $def + ['custom' => MailTemplates::get($key)['custom']];
            }
            View::render('email/index', ['d' => MailDesign::all(), 'templates' => $templates], 'E-Mail-Designer');
        });

        $router->post('/emails/design', function (): void {
            Auth::require('admin');
            $errors = [];
            foreach (['mail.brand_name', 'mail.from_name', 'mail.footer'] as $k) {
                Settings::set($k, mb_substr(Http::post(str_replace('.', '_', $k)), 0, 1000));
            }
            foreach (['mail.from_email', 'mail.reply_to'] as $k) {
                $v = mb_strtolower(Http::post(str_replace('.', '_', $k)));
                if ($v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) {
                    $errors[] = "Ungültige E-Mail-Adresse: $v";
                    continue;
                }
                Settings::set($k, $v);
            }
            foreach (['mail.color_primary', 'mail.color_background'] as $k) {
                $v = Http::post(str_replace('.', '_', $k));
                if (!MailDesign::isColor($v)) {
                    $errors[] = "Ungültige Farbe: $v";
                    continue;
                }
                Settings::set($k, strtolower($v));
            }
            if (Http::post('logo_remove') === '1') {
                Settings::set('mail.logo_url', '');
            }
            $upload = $_FILES['logo'] ?? null;
            if (is_array($upload) && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $error = $this->saveLogo($upload);
                if ($error !== '') {
                    $errors[] = $error;
                }
            }
            Audit::log('email_design_geaendert');
            Session::flash($errors ? 'error' : 'ok', $errors ? implode(' ', $errors) : 'Gestaltung gespeichert.');
            Http::redirect('/emails');
        });

        $router->get('/emails/vorlage', function (): void {
            Auth::require('admin');
            $key = $this->key();
            $def = MailTemplates::registry()[$key];
            View::render('email/edit', [
                'key' => $key,
                'def' => $def,
                'tpl' => MailTemplates::get($key),
            ], 'Vorlage: ' . $def['name']);
        });

        $router->post('/emails/vorlage', function (): void {
            Auth::require('admin');
            $key = $this->key();
            $subject = Http::post('subject');
            $body = str_replace("\r\n", "\n", (string) ($_POST['body'] ?? ''));
            if ($subject === '' || trim($body) === '') {
                Session::flash('error', 'Betreff und Text dürfen nicht leer sein.');
            } else {
                MailTemplates::save($key, mb_substr($subject, 0, 255), mb_substr($body, 0, 20000), Auth::id());
                Audit::log('email_vorlage_geaendert', null, null, $key);
                Session::flash('ok', 'Vorlage gespeichert.');
            }
            Http::redirect('/emails/vorlage?k=' . $key);
        });

        // Vorschau im eingebetteten Fenster: GET = gespeicherte Fassung, POST = gerade bearbeitete Fassung
        $preview = function (): void {
            Auth::require('admin');
            $key = $this->key();
            $override = null;
            if (Http::method() === 'POST') {
                $override = ['subject' => Http::post('subject'), 'body' => str_replace("\r\n", "\n", (string) ($_POST['body'] ?? ''))];
            }
            $mail = MailTemplates::render($key, MailTemplates::registry()[$key]['sample'], $override);
            header('X-Frame-Options: SAMEORIGIN');
            header("Content-Security-Policy: default-src 'none'; img-src https: http: data:; style-src 'unsafe-inline'; frame-ancestors 'self'");
            echo $mail['html'];
        };
        $router->get('/emails/vorschau', $preview);
        $router->post('/emails/vorschau', $preview);

        $router->post('/emails/test', function (): void {
            Auth::require('admin');
            $key = $this->key();
            $to = (string) Auth::user()['email'];
            $mail = MailTemplates::render($key, MailTemplates::registry()[$key]['sample']);
            $ok = Mailer::send($to, '[Test] ' . $mail['subject'], $mail['text'], $mail['html']);
            Audit::log('email_testversand', null, null, "$key an $to");
            Session::flash($ok ? 'ok' : 'error', $ok ? "Testmail an $to gesendet (mit Beispieldaten)." : 'Testmail konnte nicht gesendet werden.');
            Http::redirect('/emails/vorlage?k=' . $key);
        });

        $router->post('/emails/zuruecksetzen', function (): void {
            Auth::require('admin');
            $key = $this->key();
            MailTemplates::reset($key);
            Audit::log('email_vorlage_zurueckgesetzt', null, null, $key);
            Session::flash('ok', 'Vorlage auf den Standardtext zurückgesetzt.');
            Http::redirect('/emails/vorlage?k=' . $key);
        });
    }

    private function key(): string
    {
        $key = Http::query('k') ?: Http::post('k');
        if (!isset(MailTemplates::registry()[$key])) {
            http_response_code(404);
            exit('Vorlage nicht gefunden.');
        }
        return $key;
    }

    /** @param array<string, mixed> $file */
    private function saveLogo(array $file): string
    {
        if (($file['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            return 'Logo konnte nicht hochgeladen werden.';
        }
        if ((int) $file['size'] > 1024 * 1024) {
            return 'Das Logo darf höchstens 1 MB groß sein.';
        }
        $info = @getimagesize((string) $file['tmp_name']);
        if ($info === false || !isset(self::LOGO_TYPES[$info[2]])) {
            return 'Das Logo muss ein PNG-, JPG-, GIF- oder WebP-Bild sein.';
        }
        $dir = AC_ROOT . '/public/uploads';
        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            return 'Ordner public/uploads ist nicht beschreibbar.';
        }
        $name = 'logo-' . bin2hex(random_bytes(6)) . '.' . self::LOGO_TYPES[$info[2]];
        if (!move_uploaded_file((string) $file['tmp_name'], "$dir/$name")) {
            return 'Ordner public/uploads ist nicht beschreibbar.';
        }
        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', $host) ?? 'localhost';
        Settings::set('mail.logo_url', ($https ? 'https://' : 'http://') . $host . Http::asset('/uploads/' . $name));
        return '';
    }
}

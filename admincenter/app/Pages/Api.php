<?php
declare(strict_types=1);

namespace Admincenter\Pages;

use Admincenter\Calendar\CalendarService;
use Admincenter\Core\Http;
use Admincenter\Core\RateLimit;
use Admincenter\Core\Settings;
use Admincenter\Inquiries\InquiryException;
use Admincenter\Inquiries\InquiryService;
use Admincenter\Inquiries\MailboxFetcher;
use Admincenter\Jarvis\JarvisApi;
use Admincenter\Jarvis\JarvisService;
use Admincenter\Sales\PublicQuote;
use Admincenter\Licensing\LicenseService;
use Admincenter\Licensing\Signer;
use Admincenter\Tickets\TicketApi;
use Admincenter\Updates\UpdateApi;
use Admincenter\Updates\UpdateService;

/**
 * Lizenz-API für WEITBLICK-Produkte.
 *   POST /api/v1/license/validate   – Lizenz prüfen und Installation aktivieren
 *   GET  /api/v1/public-key         – öffentlicher Schlüssel zum Prüfen der Signatur
 * Anfragen (1.2.0):
 *   POST /api/v1/anfrage            – Website-Formular schickt eine Anfrage
 *   GET  /api/v1/cron               – Cronjob: Postfach abrufen und Kalender abgleichen (mit token=)
 *   GET  /api/v1/cron/anfragen      – älterer Name, macht dasselbe
 * Kalender (1.3.0):
 *   GET  /api/v1/kalender.ics       – eigene Termine zum Abonnieren in Outlook/Google (mit token=)
 * Angebote (1.4.0):
 *   GET  /api/v1/angebot?t=…        – Online-Angebot für den Kunden (HTML), POST nimmt an oder lehnt ab
 *   GET  /api/v1/angebot/pdf?t=…    – Angebot als PDF
 * JARVIS (1.5.0):
 *   /api/v1/jarvis/…                – Briefing, Suche und Vorschläge für den JARVIS-Dienst (Schlüssel nötig)
 * Tickets (1.7.0):
 *   /api/v1/tickets…                – Systeme (ELINA, JARVIS, SafetyHub, Website …) melden Tickets (Schlüssel je System)
 * Updates (1.8.0):
 *   POST /api/v1/updates/{check,download,report} – Installationen holen Updates (mit Lizenzbescheinigung)
 * Details: docs/LIZENZ-API.md, docs/ANFRAGEN.md, docs/JARVIS.md, docs/TICKETS.md
 */
final class Api
{
    public static function handle(string $method, string $path): void
    {
        header('X-Content-Type-Options: nosniff');
        try {
            if ($method === 'GET' && $path === '/api/v1/public-key') {
                Http::json(['algorithm' => 'Ed25519', 'public_key' => Signer::publicKey()]);
            }
            if ($method === 'POST' && $path === '/api/v1/license/validate') {
                self::validate();
            }
            if ($path === '/api/v1/anfrage') {
                self::inquiry($method);
            }
            if ($method === 'GET' && ($path === '/api/v1/cron' || $path === '/api/v1/cron/anfragen')) {
                self::cron();
            }
            if ($path === '/api/v1/angebot' || $path === '/api/v1/angebot/pdf') {
                PublicQuote::handle($method, $path);
            }
            if (str_starts_with($path, '/api/v1/jarvis/')) {
                JarvisApi::handle($method, $path);
            }
            if (str_starts_with($path, '/api/v1/updates/')) {
                UpdateApi::handle($method, $path);
            }
            if ($path === '/api/v1/tickets' || str_starts_with($path, '/api/v1/tickets/')) {
                TicketApi::handle($method, $path);
            }
            if ($method === 'GET' && $path === '/api/v1/kalender.ics') {
                self::calendarExport();
            }
            Http::json(['error' => 'not_found'], 404);
        } catch (\Throwable $e) {
            error_log((string) $e);
            Http::json(['error' => 'server_error'], 500);
        }
    }

    private static function validate(): void
    {
        $ip = Http::ip();
        if (RateLimit::tooMany('api', $ip, 30, 15)) {
            Http::json(LicenseService::fail('rate_limited'), 429);
        }
        $raw = (string) file_get_contents('php://input');
        $in = json_decode($raw, true);
        if (!is_array($in)) {
            $in = $_POST;
        }
        $str = static fn (string $k): string => is_string($in[$k] ?? null) ? (string) $in[$k] : '';

        $result = LicenseService::validate(
            $str('product'),
            $str('email'),
            $str('license_key'),
            $str('installation_id'),
            $str('label'),
            $ip
        );
        if (!$result['valid'] && in_array($result['reason'], ['invalid_key', 'email_mismatch', 'invalid_request'], true)) {
            RateLimit::hit('api', $ip);
        }
        if ($result['valid']) {
            // Ab 1.8.0: installierte Version merken (optional mitgeschickt)
            UpdateService::seen((int) $result['license']['license_id'], trim($str('installation_id')), trim($str('version')));
        }
        Http::json($result, $result['valid'] ? 200 : 403);
    }

    /** Website-Formular: als normales HTML-Formular (Weiterleitung auf die Danke-Seite) oder per fetch() mit JSON. */
    private static function inquiry(string $method): void
    {
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin !== '' && self::originAllowed($origin)) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Vary: Origin');
            header('Access-Control-Allow-Methods: POST, OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type, Accept');
            header('Access-Control-Max-Age: 86400');
        }
        if ($method === 'OPTIONS') {
            http_response_code(204);
            exit;
        }
        if ($method !== 'POST') {
            Http::json(['error' => 'method_not_allowed'], 405);
        }
        $raw = (string) file_get_contents('php://input');
        $isJson = str_contains(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json');
        $in = $isJson ? json_decode($raw, true) : $_POST;
        $in = is_array($in) ? $in : [];
        $wantsJson = $isJson || str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');

        $respond = static function (bool $ok, string $error = '', int $status = 200) use ($wantsJson): never {
            if ($wantsJson) {
                Http::json($ok ? ['ok' => true] : ['ok' => false, 'error' => $error], $status);
            }
            $thanks = Settings::get('inquiry.thanks_url');
            if ($ok && preg_match('#^https?://#i', $thanks)) {
                header('Location: ' . $thanks, true, 303);
                exit;
            }
            http_response_code($status);
            header('Content-Type: text/html; charset=utf-8');
            $msg = $ok ? 'Vielen Dank! Ihre Anfrage ist bei uns eingegangen. Wir melden uns so bald wie möglich.' : 'Die Anfrage konnte nicht gesendet werden: ' . $error;
            echo '<!doctype html><html lang="de"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Anfrage</title>'
                . '<body style="font-family:system-ui,sans-serif;max-width:560px;margin:48px auto;padding:0 16px;line-height:1.5">'
                . '<p>' . htmlspecialchars($msg, ENT_QUOTES) . '</p>'
                . (!$ok ? '<p><a href="javascript:history.back()">Zurück zum Formular</a></p>' : '')
                . '</body></html>';
            exit;
        };

        $formKey = Settings::get('inquiry.form_key');
        $given = is_string($in['form_key'] ?? null) ? $in['form_key'] : '';
        if ($formKey === '' || !hash_equals($formKey, $given)) {
            $respond(false, 'Formular ist nicht freigeschaltet.', 403);
        }
        // Spam-Falle: Feld "website" ist im Formular unsichtbar; Menschen lassen es leer
        if (is_string($in['website'] ?? null) && trim($in['website']) !== '') {
            $respond(true);
        }
        $ip = Http::ip();
        if (RateLimit::tooMany('inquiry', $ip, 5, 10)) {
            $respond(false, 'Zu viele Anfragen in kurzer Zeit. Bitte später erneut versuchen.', 429);
        }
        RateLimit::hit('inquiry', $ip);
        try {
            InquiryService::create($in, 'web');
        } catch (InquiryException $e) {
            $respond(false, $e->getMessage(), 422);
        }
        $respond(true);
    }

    private static function originAllowed(string $origin): bool
    {
        foreach (preg_split('/[\s,]+/', Settings::get('inquiry.allowed_origins')) ?: [] as $allowed) {
            if ($allowed !== '' && strcasecmp(rtrim($allowed, '/'), $origin) === 0) {
                return true;
            }
        }
        return false;
    }

    /** Cronjob: Postfach abrufen, Kalender abgleichen, Tagesbriefing senden. Token steht unter Anfragen → Einstellungen. */
    private static function cron(): void
    {
        $token = Settings::get('inquiry.cron_token');
        if ($token === '' || !hash_equals($token, Http::query('token'))) {
            Http::json(['error' => 'forbidden'], 403);
        }
        $mail = MailboxFetcher::configured() ? MailboxFetcher::run() : ['skipped' => 'Postfach nicht eingerichtet'];
        $cal = CalendarService::syncDue();
        $briefing = false;
        try {
            $briefing = JarvisService::sendBriefingIfDue();
        } catch (\Throwable $e) {
            error_log((string) $e);
        }
        Http::json(['anfragen' => $mail, 'kalender' => $cal, 'briefing' => $briefing]);
    }

    /** Eigene Termine als Kalender-Abo. */
    private static function calendarExport(): void
    {
        $token = Settings::get('calendar.export_token');
        if ($token === '' || !hash_equals($token, Http::query('token'))) {
            Http::json(['error' => 'forbidden'], 403);
        }
        header('Content-Type: text/calendar; charset=utf-8');
        header('Content-Disposition: inline; filename="weitblick-admincenter.ics"');
        header('Cache-Control: no-store');
        echo CalendarService::exportIcs();
        exit;
    }
}

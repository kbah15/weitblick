<?php
declare(strict_types=1);

namespace Admincenter\Modules\Inquiries;

use Admincenter\Core\Audit;
use Admincenter\Core\Auth;
use Admincenter\Core\Db;
use Admincenter\Core\Http;
use Admincenter\Core\Module;
use Admincenter\Core\Router;
use Admincenter\Core\Secret;
use Admincenter\Core\Session;
use Admincenter\Core\Settings;
use Admincenter\Core\View;
use Admincenter\Inquiries\InquiryException;
use Admincenter\Inquiries\InquiryService as S;
use Admincenter\Inquiries\MailboxFetcher;

/** Anfragen aus Website-Formular, Postfach und manueller Erfassung. */
final class InquiriesModule implements Module
{
    private const OPEN = ['new', 'open', 'waiting'];

    public function menu(): array
    {
        return [['label' => 'Anfragen', 'path' => '/anfragen', 'order' => 10, 'role' => 'viewer']];
    }

    public function routes(Router $router): void
    {
        $router->get('/anfragen', function (): void {
            Auth::require('viewer');
            $fetch = null;
            try {
                $fetch = MailboxFetcher::runIfDue();
            } catch (\Throwable $e) {
                error_log((string) $e);
            }
            if ($fetch && ($fetch['new'] || $fetch['appended'])) {
                Session::flash('ok', sprintf('Postfach abgerufen: %d neue Anfrage(n), %d Antwort(en) zugeordnet.', $fetch['new'], $fetch['appended']));
            }
            $status = Http::query('status', 'offen');
            $q = Http::query('q');
            $where = [];
            $params = [];
            if ($status === 'offen') {
                $where[] = "i.status IN ('new', 'open', 'waiting')";
            } elseif (isset(S::STATUS[$status])) {
                $where[] = 'i.status = ?';
                $params[] = $status;
            } else {
                $status = 'alle';
                $where[] = "i.status <> 'spam'";
            }
            if ($q !== '') {
                $where[] = '(i.number LIKE ? OR i.name LIKE ? OR i.company LIKE ? OR i.email LIKE ? OR i.subject LIKE ? OR i.message LIKE ?)';
                array_push($params, ...array_fill(0, 6, "%$q%"));
            }
            $rows = Db::all(
                'SELECT i.id, i.number, i.source, i.status, i.name, i.company, i.email, i.subject, i.received_at, i.answered_at,
                        c.name AS customer_name, u.name AS assigned_name
                 FROM inquiries i LEFT JOIN customers c ON c.id = i.customer_id LEFT JOIN users u ON u.id = i.assigned_to
                 WHERE ' . implode(' AND ', $where) . '
                 ORDER BY FIELD(i.status, \'new\') DESC, i.received_at DESC LIMIT 200',
                $params
            );
            $counts = [];
            foreach (Db::all('SELECT status, COUNT(*) AS n FROM inquiries GROUP BY status') as $r) {
                $counts[(string) $r['status']] = (int) $r['n'];
            }
            View::render('inquiries/index', [
                'rows' => $rows,
                'status' => $status,
                'q' => $q,
                'counts' => $counts,
                'mailbox' => MailboxFetcher::configured(),
                'lastFetch' => json_decode(Settings::get('inquiry.last_fetch_result', '{}'), true) ?: [],
            ], 'Anfragen');
        });

        $router->post('/anfragen/abrufen', function (): void {
            Auth::require('staff');
            $r = MailboxFetcher::run();
            if ($r['error'] !== '') {
                Session::flash('error', 'Postfach konnte nicht abgerufen werden: ' . $r['error']);
            } else {
                Session::flash('ok', sprintf('Postfach abgerufen: %d neue Anfrage(n), %d Antwort(en) zugeordnet, %d übersprungen.', $r['new'], $r['appended'], $r['skipped']));
            }
            Http::redirect('/anfragen');
        });

        $router->get('/anfragen/neu', function (): void {
            Auth::require('staff');
            View::render('inquiries/form', ['i' => [], 'error' => '', 'products' => $this->products()], 'Anfrage erfassen');
        });

        $router->post('/anfragen/neu', function (): void {
            Auth::require('staff');
            $in = [];
            foreach (['name', 'company', 'email', 'phone', 'subject', 'product'] as $f) {
                $in[$f] = Http::post($f);
            }
            $in['message'] = (string) ($_POST['message'] ?? '');
            try {
                $id = S::create($in, 'manual', ['user_id' => Auth::id()]);
            } catch (InquiryException $e) {
                View::render('inquiries/form', ['i' => $in, 'error' => $e->getMessage(), 'products' => $this->products()], 'Anfrage erfassen');
                return;
            }
            Session::flash('ok', 'Anfrage erfasst.');
            Http::redirect("/anfragen/$id");
        });

        $router->get('/anfragen/{id}', function (int $id): void {
            Auth::require('viewer');
            $inq = $this->load($id);
            View::render('inquiries/show', [
                'i' => $inq,
                'events' => S::events($id),
                'users' => Db::all('SELECT id, name FROM users WHERE active = 1 ORDER BY name'),
                'customers' => Db::all('SELECT id, name FROM customers ORDER BY name'),
                'emailMatch' => $inq['email'] ? Db::all('SELECT id, name FROM customers WHERE email = ? ORDER BY name', [$inq['email']]) : [],
                'quotes' => Db::all('SELECT id, number, title, status, gross_total FROM quotes WHERE inquiry_id = ? ORDER BY id', [$id]),
                'appointments' => \Admincenter\Calendar\CalendarService::forInquiry($id),
                'earlier' => $inq['email'] ? Db::all('SELECT id, number, subject, received_at, status FROM inquiries WHERE email = ? AND id <> ? ORDER BY received_at DESC LIMIT 10', [$inq['email'], $id]) : [],
                'draft' => (int) Http::query('vorschlag') > 0 ? \Admincenter\Jarvis\JarvisService::replyDraft((int) Http::query('vorschlag'), $id) : null,
            ], (string) $inq['number']);
        });

        $this->action($router, 'status', function (int $id): string {
            S::setStatus($id, Http::post('status'), Auth::id());
            return 'Status geändert.';
        });
        $this->action($router, 'zuweisen', function (int $id): string {
            $uid = Http::post('user_id');
            S::assign($id, $uid === '' ? null : (int) $uid, Auth::id());
            return 'Zuständigkeit gespeichert.';
        });
        $this->action($router, 'notiz', function (int $id): string {
            S::note($id, (string) ($_POST['note'] ?? ''), Auth::id());
            return 'Notiz gespeichert.';
        });
        $this->action($router, 'antworten', function (int $id): string {
            S::reply($id, (string) ($_POST['reply'] ?? ''), Auth::id());
            return 'Antwort gesendet.';
        });
        $this->action($router, 'kunde', function (int $id): string {
            $cid = Http::post('customer_id');
            S::linkCustomer($id, $cid === '' ? null : (int) $cid, Auth::id());
            return $cid === '' ? 'Kundenverknüpfung entfernt.' : 'Mit Kunde verknüpft.';
        });
        $this->action($router, 'kunde-neu', function (int $id): string {
            S::createCustomer($id, Auth::id());
            return 'Kunde angelegt und verknüpft.';
        });

        $router->get('/anfragen/einstellungen', function (): void {
            Auth::require('admin');
            foreach (['inquiry.form_key', 'inquiry.cron_token'] as $k) {
                if (Settings::get($k) === '') {
                    Settings::set($k, bin2hex(random_bytes(16)));
                }
            }
            $s = [];
            foreach (['notify_email', 'confirm', 'thanks_url', 'allowed_origins', 'form_key', 'cron_token', 'imap_enabled', 'imap_host', 'imap_port', 'imap_security', 'imap_user', 'imap_folder'] as $k) {
                $s[$k] = Settings::get('inquiry.' . $k);
            }
            $s['imap_pass_set'] = Settings::get('inquiry.imap_pass') !== '';
            View::render('inquiries/settings', [
                's' => $s,
                'notifyDefault' => S::notifyAddresses(),
                'formUrl' => Http::absoluteUrl('/api/v1/anfrage'),
                'cronUrl' => Http::absoluteUrl('/api/v1/cron?token=' . $s['cron_token']),
                'products' => $this->products(),
                'lastFetch' => json_decode(Settings::get('inquiry.last_fetch_result', '{}'), true) ?: [],
            ], 'Anfragen · Einstellungen');
        });

        $router->post('/anfragen/einstellungen', function (): void {
            Auth::require('admin');
            $errors = [];
            $notify = trim(Http::post('notify_email'));
            foreach (preg_split('/[\s,;]+/', $notify) ?: [] as $addr) {
                if ($addr !== '' && !filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                    $errors[] = "Ungültige Adresse: $addr";
                }
            }
            if (!$errors) {
                Settings::set('inquiry.notify_email', mb_strtolower($notify));
            }
            Settings::set('inquiry.confirm', Http::post('confirm') === '1' ? '1' : '0');
            $thanks = Http::post('thanks_url');
            if ($thanks !== '' && !preg_match('#^https?://\S+$#i', $thanks)) {
                $errors[] = 'Die Danke-Seite muss mit http:// oder https:// beginnen.';
            } else {
                Settings::set('inquiry.thanks_url', $thanks);
            }
            $origins = [];
            foreach (preg_split('/[\s,]+/', Http::post('allowed_origins')) ?: [] as $o) {
                if ($o === '') {
                    continue;
                }
                if (!preg_match('#^https?://[A-Za-z0-9.\-]+(:\d+)?/?$#', $o)) {
                    $errors[] = "Ungültige Website-Adresse: $o (nur z. B. https://www.weitblick.at)";
                    continue;
                }
                $origins[] = rtrim(strtolower($o), '/');
            }
            Settings::set('inquiry.allowed_origins', implode("\n", $origins));

            Settings::set('inquiry.imap_enabled', Http::post('imap_enabled') === '1' ? '1' : '0');
            $host = strtolower(Http::post('imap_host'));
            if ($host !== '' && !preg_match('/^[a-z0-9.\-]+$/', $host)) {
                $errors[] = 'Ungültiger Mailserver.';
            } else {
                Settings::set('inquiry.imap_host', $host);
            }
            $security = in_array(Http::post('imap_security'), ['ssl', 'starttls', 'none'], true) ? Http::post('imap_security') : 'ssl';
            Settings::set('inquiry.imap_security', $security);
            $port = (int) Http::post('imap_port');
            Settings::set('inquiry.imap_port', (string) ($port > 0 && $port < 65536 ? $port : ($security === 'ssl' ? 993 : 143)));
            Settings::set('inquiry.imap_user', Http::post('imap_user'));
            Settings::set('inquiry.imap_folder', Http::post('imap_folder') ?: 'INBOX');
            $pass = (string) ($_POST['imap_pass'] ?? '');
            if ($pass !== '') {
                Settings::set('inquiry.imap_pass', Secret::encrypt($pass));
            }
            Audit::log('anfragen_einstellungen');
            Session::flash($errors ? 'error' : 'ok', $errors ? implode(' ', $errors) : 'Einstellungen gespeichert.');
            Http::redirect('/anfragen/einstellungen');
        });

        $router->post('/anfragen/einstellungen/test', function (): void {
            Auth::require('admin');
            try {
                $n = MailboxFetcher::test();
                Session::flash('ok', "Verbindung zum Postfach klappt. $n ungelesene Mail(s) warten.");
            } catch (\Throwable $e) {
                Session::flash('error', 'Verbindung fehlgeschlagen: ' . $e->getMessage());
            }
            Http::redirect('/anfragen/einstellungen');
        });

        $router->post('/anfragen/einstellungen/neuer-schluessel', function (): void {
            Auth::require('admin');
            $which = Http::post('which') === 'cron' ? 'inquiry.cron_token' : 'inquiry.form_key';
            Settings::set($which, bin2hex(random_bytes(16)));
            Audit::log('anfragen_schluessel_neu', null, null, $which);
            Session::flash('ok', $which === 'inquiry.form_key'
                ? 'Neuer Formular-Schlüssel erzeugt. Bitte im Formular auf der Website austauschen.'
                : 'Neue Cronjob-Adresse erzeugt. Bitte beim Cronjob austauschen.');
            Http::redirect('/anfragen/einstellungen');
        });
    }

    /** POST /anfragen/{id}/<name> für Mitarbeiter, mit Meldung und Rücksprung zur Anfrage. */
    private function action(Router $router, string $name, callable $fn): void
    {
        $router->post('/anfragen/{id}/' . $name, function (int $id) use ($fn): void {
            Auth::require('staff');
            $this->load($id);
            try {
                Session::flash('ok', $fn($id));
            } catch (InquiryException $e) {
                Session::flash('error', $e->getMessage());
            }
            Http::redirect("/anfragen/$id");
        });
    }

    /** @return array<string, mixed> */
    private function load(int $id): array
    {
        try {
            return S::find($id);
        } catch (InquiryException) {
            http_response_code(404);
            exit('Anfrage nicht gefunden.');
        }
    }

    /** @return list<array<string, mixed>> */
    private function products(): array
    {
        return Db::all('SELECT id, code, name FROM products WHERE active = 1 ORDER BY name');
    }
}

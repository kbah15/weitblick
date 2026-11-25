<?php
declare(strict_types=1);

namespace Admincenter\Modules\Tickets;

use Admincenter\Core\Audit;
use Admincenter\Core\Auth;
use Admincenter\Core\Db;
use Admincenter\Core\Http;
use Admincenter\Core\Module;
use Admincenter\Core\Router;
use Admincenter\Core\Session;
use Admincenter\Core\Settings;
use Admincenter\Core\View;
use Admincenter\Tickets\TicketException;
use Admincenter\Tickets\TicketService as T;

/** Tickets aus allen Systemen an einem Ort. */
final class TicketsModule implements Module
{
    public function menu(): array
    {
        return [['label' => 'Tickets', 'path' => '/tickets', 'order' => 8, 'role' => 'viewer']];
    }

    public function routes(Router $router): void
    {
        $router->get('/tickets', function (): void {
            Auth::require('viewer');
            $status = Http::query('status', 'offen');
            $system = (int) Http::query('system');
            $priority = Http::query('prioritaet');
            $mine = Http::query('meine') === '1';
            $q = Http::query('q');
            $where = [];
            $params = [];
            if ($status === 'offen') {
                $where[] = "t.status IN ('new', 'open', 'waiting')";
            } elseif (isset(T::STATUS[$status])) {
                $where[] = 't.status = ?';
                $params[] = $status;
            } else {
                $status = 'alle';
                $where[] = '1 = 1';
            }
            if ($system > 0) {
                $where[] = 't.system_id = ?';
                $params[] = $system;
            } elseif (Http::query('system') === 'manuell') {
                $where[] = 't.system_id IS NULL';
            }
            if (isset(T::PRIORITY[$priority])) {
                $where[] = 't.priority = ?';
                $params[] = $priority;
            }
            if ($mine) {
                $where[] = 't.assigned_to = ?';
                $params[] = Auth::id();
            }
            if ($q !== '') {
                $like = '%' . strtr($q, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
                $where[] = '(t.number LIKE ? OR t.title LIKE ? OR t.description LIKE ? OR t.reporter_name LIKE ? OR t.reporter_email LIKE ? OR t.external_ref LIKE ?)';
                array_push($params, ...array_fill(0, 6, $like));
            }
            $rows = Db::all(
                "SELECT t.id, t.number, t.title, t.type, t.priority, t.status, t.reporter_name, t.reporter_email, t.created_at, t.updated_at,
                        s.name AS system_name, s.color AS system_color, c.name AS customer_name, u.name AS assigned_name
                 FROM tickets t LEFT JOIN ticket_systems s ON s.id = t.system_id LEFT JOIN customers c ON c.id = t.customer_id LEFT JOIN users u ON u.id = t.assigned_to
                 WHERE " . implode(' AND ', $where) . "
                 ORDER BY FIELD(t.status, 'new', 'open', 'waiting', 'resolved', 'closed'), FIELD(t.priority, 'urgent', 'high', 'normal', 'low'), t.created_at DESC LIMIT 300",
                $params
            );
            $counts = [];
            foreach (Db::all('SELECT status, COUNT(*) AS n FROM tickets GROUP BY status') as $r) {
                $counts[(string) $r['status']] = (int) $r['n'];
            }
            View::render('tickets/index', [
                'rows' => $rows,
                'status' => $status,
                'system' => $system > 0 ? (string) $system : Http::query('system'),
                'priority' => $priority,
                'mine' => $mine,
                'q' => $q,
                'counts' => $counts,
                'systems' => T::systems(),
                'urgent' => (int) Db::value("SELECT COUNT(*) FROM tickets WHERE status IN ('new', 'open', 'waiting') AND priority = 'urgent'"),
            ], 'Tickets');
        });

        $router->get('/tickets/neu', function (): void {
            Auth::require('staff');
            $this->form([], '');
        });

        $router->post('/tickets/neu', function (): void {
            Auth::require('staff');
            $in = [];
            foreach (['title', 'priority', 'type', 'category', 'reporter_name', 'reporter_email', 'product', 'customer_id', 'system_id'] as $f) {
                $in[$f] = Http::post($f);
            }
            $in['description'] = (string) ($_POST['description'] ?? '');
            try {
                $system = (int) $in['system_id'] > 0 ? T::system((int) $in['system_id']) : null;
                $r = T::create($in, $system);
                if (Http::post('take') === '1') {
                    T::assign($r['id'], Auth::id(), Auth::id());
                }
            } catch (TicketException $e) {
                $this->form($in, $e->getMessage());
                return;
            }
            Session::flash('ok', 'Ticket ' . $r['number'] . ' erfasst.');
            Http::redirect('/tickets/' . $r['id']);
        });

        $router->get('/tickets/{id}', function (int $id): void {
            Auth::require('viewer');
            $t = $this->load($id);
            View::render('tickets/show', [
                't' => $t,
                'context' => T::context($t),
                'events' => T::events($id),
                'users' => Db::all('SELECT id, name FROM users WHERE active = 1 ORDER BY name'),
                'customers' => Db::all('SELECT id, name FROM customers ORDER BY name'),
                'earlier' => $t['reporter_email'] ? Db::all('SELECT id, number, title, status, created_at FROM tickets WHERE reporter_email = ? AND id <> ? ORDER BY id DESC LIMIT 10', [$t['reporter_email'], $id]) : [],
            ], (string) $t['number']);
        });

        $this->action($router, 'status', function (int $id): string {
            T::setStatus($id, Http::post('status'), Auth::id());
            return 'Status geändert.';
        });
        $this->action($router, 'prioritaet', function (int $id): string {
            T::setPriority($id, Http::post('priority'), Auth::id());
            return 'Priorität geändert.';
        });
        $this->action($router, 'zuweisen', function (int $id): string {
            $uid = Http::post('user_id');
            T::assign($id, $uid === '' ? null : (int) $uid, Auth::id());
            return 'Zuständigkeit gespeichert.';
        });
        $this->action($router, 'uebernehmen', function (int $id): string {
            T::assign($id, Auth::id(), Auth::id());
            return 'Du bist jetzt zuständig.';
        });
        $this->action($router, 'kunde', function (int $id): string {
            $cid = Http::post('customer_id');
            T::linkCustomer($id, $cid === '' ? null : (int) $cid, Auth::id());
            return $cid === '' ? 'Kundenverknüpfung entfernt.' : 'Mit Kunde verknüpft.';
        });
        $this->action($router, 'notiz', function (int $id): string {
            T::note($id, (string) ($_POST['note'] ?? ''), Auth::id());
            return 'Notiz gespeichert.';
        });
        $this->action($router, 'antworten', function (int $id): string {
            $status = Http::post('then_status');
            $mailed = T::reply($id, (string) ($_POST['reply'] ?? ''), Auth::id(), Http::post('mail') === '1', $status === '' ? null : $status);
            return $mailed ? 'Antwort gespeichert und per E-Mail gesendet.' : 'Antwort gespeichert (für das System sichtbar, keine E-Mail).';
        });

        // ------------------------------------------------------------ Systeme und Schlüssel

        $router->get('/tickets/systeme', function (): void {
            Auth::require('admin');
            $this->systems(null, null);
        });

        $router->post('/tickets/systeme/neu', function (): void {
            Auth::require('admin');
            try {
                $id = T::saveSystem(null, $this->systemInput());
            } catch (TicketException $e) {
                Session::flash('error', $e->getMessage());
                Http::redirect('/tickets/systeme#neu');
            }
            Session::flash('ok', 'System angelegt. Jetzt einen Schlüssel erzeugen.');
            Http::redirect('/tickets/systeme#system-' . $id);
        });

        $router->post('/tickets/systeme/{id}', function (int $id): void {
            Auth::require('admin');
            try {
                T::saveSystem($id, $this->systemInput());
                Session::flash('ok', 'System gespeichert.');
            } catch (TicketException $e) {
                Session::flash('error', $e->getMessage());
            }
            Http::redirect('/tickets/systeme#system-' . $id);
        });

        $router->post('/tickets/systeme/{id}/schluessel', function (int $id): void {
            Auth::require('admin');
            try {
                $this->systems($id, T::newKey($id));
            } catch (TicketException $e) {
                Session::flash('error', $e->getMessage());
                Http::redirect('/tickets/systeme');
            }
        });

        $router->post('/tickets/systeme/{id}/widerrufen', function (int $id): void {
            Auth::require('admin');
            try {
                T::revokeKey($id);
                Session::flash('ok', 'Schlüssel widerrufen. Das System kann keine Tickets mehr melden.');
            } catch (TicketException $e) {
                Session::flash('error', $e->getMessage());
            }
            Http::redirect('/tickets/systeme#system-' . $id);
        });

        $router->post('/tickets/einstellungen', function (): void {
            Auth::require('admin');
            $list = [];
            foreach (preg_split('/[\s,;]+/', mb_strtolower(Http::post('notify_email'))) ?: [] as $addr) {
                if ($addr === '') {
                    continue;
                }
                if (!filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                    Session::flash('error', "Ungültige Adresse: $addr");
                    Http::redirect('/tickets/systeme');
                }
                $list[] = $addr;
            }
            Settings::set('ticket.notify_email', implode(', ', array_unique($list)));
            Audit::log('tickets_einstellungen');
            Session::flash('ok', 'Einstellungen gespeichert.');
            Http::redirect('/tickets/systeme');
        });
    }

    private function systems(?int $keyFor, ?string $newKey): void
    {
        View::render('tickets/systems', [
            'systems' => T::systems(),
            'keyFor' => $keyFor,
            'newKey' => $newKey,
            'apiBase' => Http::absoluteUrl('/api/v1/tickets'),
            'notify' => Settings::get('ticket.notify_email'),
            'notifyDefault' => T::notifyAddresses(null),
            'users' => Db::all('SELECT id, name FROM users WHERE active = 1 ORDER BY name'),
            'products' => Db::all('SELECT id, name FROM products WHERE active = 1 ORDER BY name'),
        ], 'Tickets · Systeme');
    }

    /** @return array<string, string> */
    private function systemInput(): array
    {
        $in = [];
        foreach (['code', 'name', 'description', 'color', 'product_id', 'default_assignee', 'notify_email'] as $f) {
            $in[$f] = Http::post($f);
        }
        $in['active'] = Http::post('active') === '1' ? '1' : '0';
        $in['jarvis_visible'] = Http::post('jarvis_visible') === '1' ? '1' : '0';
        return $in;
    }

    /** @param array<string, mixed> $in */
    private function form(array $in, string $error): void
    {
        View::render('tickets/form', [
            't' => $in,
            'error' => $error,
            'systems' => T::systems(true),
            'customers' => Db::all('SELECT id, name FROM customers ORDER BY name'),
            'products' => Db::all('SELECT id, code, name FROM products WHERE active = 1 ORDER BY name'),
        ], 'Ticket erfassen');
    }

    /** POST /tickets/{id}/<name> für Mitarbeiter, mit Meldung und Rücksprung zum Ticket. */
    private function action(Router $router, string $name, callable $fn): void
    {
        $router->post('/tickets/{id}/' . $name, function (int $id) use ($fn): void {
            Auth::require('staff');
            $this->load($id);
            try {
                Session::flash('ok', $fn($id));
            } catch (TicketException $e) {
                Session::flash('error', $e->getMessage());
            }
            Http::redirect("/tickets/$id");
        });
    }

    /** @return array<string, mixed> */
    private function load(int $id): array
    {
        try {
            return T::find($id);
        } catch (TicketException) {
            http_response_code(404);
            exit('Ticket nicht gefunden.');
        }
    }
}

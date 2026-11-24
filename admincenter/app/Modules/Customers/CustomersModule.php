<?php
declare(strict_types=1);

namespace Admincenter\Modules\Customers;

use Admincenter\Core\Audit;
use Admincenter\Core\Auth;
use Admincenter\Core\Db;
use Admincenter\Core\Http;
use Admincenter\Core\Module;
use Admincenter\Core\Router;
use Admincenter\Core\Session;
use Admincenter\Core\View;

final class CustomersModule implements Module
{
    private const FIELDS = ['name', 'contact_person', 'email', 'phone', 'address', 'notes'];

    public function menu(): array
    {
        return [['label' => 'Kunden', 'path' => '/kunden', 'order' => 20, 'role' => 'viewer']];
    }

    public function routes(Router $router): void
    {
        $router->get('/kunden', function (): void {
            Auth::require('viewer');
            $q = Http::query('q');
            $rows = $q === ''
                ? Db::all('SELECT c.*, (SELECT COUNT(*) FROM license_packages p WHERE p.customer_id = c.id) AS packages FROM customers c ORDER BY c.name')
                : Db::all(
                    'SELECT c.*, (SELECT COUNT(*) FROM license_packages p WHERE p.customer_id = c.id) AS packages FROM customers c
                     WHERE c.name LIKE ? OR c.email LIKE ? OR c.contact_person LIKE ? ORDER BY c.name',
                    ["%$q%", "%$q%", "%$q%"]
                );
            View::render('customers/index', ['rows' => $rows, 'q' => $q], 'Kunden');
        });

        $router->get('/kunden/neu', function (): void {
            Auth::require('staff');
            View::render('customers/form', ['c' => array_fill_keys(self::FIELDS, ''), 'id' => null, 'error' => ''], 'Neuer Kunde');
        });

        $router->post('/kunden/neu', function (): void {
            Auth::require('staff');
            [$data, $error] = $this->input();
            if ($error !== '') {
                View::render('customers/form', ['c' => $data, 'id' => null, 'error' => $error], 'Neuer Kunde');
                return;
            }
            $now = Db::now();
            $id = Db::insert('customers', $data + ['created_at' => $now, 'updated_at' => $now]);
            Audit::log('kunde_angelegt', 'customer', $id, (string) $data['name']);
            Session::flash('ok', 'Kunde angelegt.');
            Http::redirect("/kunden/$id");
        });

        $router->get('/kunden/{id}', function (int $id): void {
            Auth::require('viewer');
            $c = Db::one('SELECT * FROM customers WHERE id = ?', [$id]) ?? $this->notFound();
            $packages = Db::all(
                "SELECT p.*, pr.name AS product_name,
                        (SELECT COUNT(*) FROM licenses l WHERE l.package_id = p.id AND l.status <> 'revoked') AS used
                 FROM license_packages p JOIN products pr ON pr.id = p.product_id
                 WHERE p.customer_id = ? ORDER BY p.id DESC",
                [$id]
            );
            View::render('customers/show', [
                'c' => $c,
                'packages' => $packages,
                'inquiries' => Db::all('SELECT id, number, subject, status, received_at FROM inquiries WHERE customer_id = ? ORDER BY received_at DESC LIMIT 20', [$id]),
                'appointments' => \Admincenter\Calendar\CalendarService::forCustomer($id),
                'quotes' => Db::all('SELECT id, number, title, status, gross_total, quote_date FROM quotes WHERE customer_id = ? ORDER BY id DESC LIMIT 20', [$id]),
                'orders' => Db::all('SELECT id, number, title, status, net_total FROM orders WHERE customer_id = ? ORDER BY id DESC LIMIT 20', [$id]),
            ], (string) $c['name']);
        });

        $router->get('/kunden/{id}/bearbeiten', function (int $id): void {
            Auth::require('staff');
            $c = Db::one('SELECT * FROM customers WHERE id = ?', [$id]) ?? $this->notFound();
            View::render('customers/form', ['c' => $c, 'id' => $id, 'error' => ''], 'Kunde bearbeiten');
        });

        $router->post('/kunden/{id}/bearbeiten', function (int $id): void {
            Auth::require('staff');
            Db::one('SELECT id FROM customers WHERE id = ?', [$id]) ?? $this->notFound();
            [$data, $error] = $this->input();
            if ($error !== '') {
                View::render('customers/form', ['c' => $data, 'id' => $id, 'error' => $error], 'Kunde bearbeiten');
                return;
            }
            Db::update('customers', $id, $data + ['updated_at' => Db::now()]);
            Audit::log('kunde_geaendert', 'customer', $id, (string) $data['name']);
            Session::flash('ok', 'Gespeichert.');
            Http::redirect("/kunden/$id");
        });
    }

    /** @return array{0: array<string, string|null>, 1: string} */
    private function input(): array
    {
        $data = [];
        foreach (self::FIELDS as $f) {
            $v = Http::post($f);
            $data[$f] = $v === '' ? null : $v;
        }
        if ($data['email'] !== null) {
            $data['email'] = mb_strtolower((string) $data['email']);
        }
        $error = '';
        if (($data['name'] ?? '') === '' || $data['name'] === null) {
            $error = 'Bitte einen Namen angeben.';
            $data['name'] = '';
        } elseif ($data['email'] !== null && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $error = 'Die E-Mail-Adresse ist ungültig.';
        }
        return [$data, $error];
    }

    private function notFound(): never
    {
        http_response_code(404);
        exit('Kunde nicht gefunden.');
    }
}

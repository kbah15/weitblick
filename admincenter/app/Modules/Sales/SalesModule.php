<?php
declare(strict_types=1);

namespace Admincenter\Modules\Sales;

use Admincenter\Core\Audit;
use Admincenter\Core\Auth;
use Admincenter\Core\Db;
use Admincenter\Core\Http;
use Admincenter\Core\Module;
use Admincenter\Core\Router;
use Admincenter\Core\Session;
use Admincenter\Core\Settings;
use Admincenter\Core\View;
use Admincenter\Sales\Company;
use Admincenter\Sales\PriceList;
use Admincenter\Sales\QuotePdf;
use Admincenter\Sales\SalesException;
use Admincenter\Sales\SalesService as S;

/** Angebote & Aufträge. */
final class SalesModule implements Module
{
    public function menu(): array
    {
        return [
            ['label' => 'Angebote', 'path' => '/angebote', 'order' => 25, 'role' => 'viewer'],
            ['label' => 'Aufträge', 'path' => '/auftraege', 'order' => 26, 'role' => 'viewer'],
        ];
    }

    public function routes(Router $router): void
    {
        $this->quoteRoutes($router);
        $this->orderRoutes($router);

        $router->get('/angebote/einstellungen', function (): void {
            Auth::require('admin');
            View::render('sales/settings', ['c' => Company::all()], 'Angebote · Firmendaten');
        });

        $router->post('/angebote/einstellungen', function (): void {
            Auth::require('admin');
            foreach (array_keys(Company::FIELDS) as $k) {
                $field = str_replace('.', '_', $k);
                if ($k === 'company.small_business') {
                    Settings::set($k, Http::post($field) === '1' ? '1' : '0');
                    continue;
                }
                $v = in_array($k, ['company.address', 'quote.intro', 'quote.closing', 'company.payment_terms'], true)
                    ? trim(str_replace("\r\n", "\n", (string) ($_POST[$field] ?? '')))
                    : Http::post($field);
                if ($k === 'company.tax_rate' && S::number($v) <= 0 && $v !== '0') {
                    $v = '20';
                }
                if ($k === 'company.validity_days') {
                    $v = (string) max(1, min(365, (int) $v ?: 30));
                }
                Settings::set($k, mb_substr($v, 0, 2000));
            }
            Audit::log('firmendaten_geaendert');
            Session::flash('ok', 'Firmendaten gespeichert.');
            Http::redirect('/angebote/einstellungen');
        });
    }

    private function quoteRoutes(Router $router): void
    {
        $router->get('/angebote', function (): void {
            Auth::require('viewer');
            $status = Http::query('status', 'offen');
            $q = Http::query('q');
            $where = [];
            $params = [];
            if ($status === 'offen') {
                $where[] = "q.status IN ('draft', 'sent')";
            } elseif (isset(S::QUOTE_STATUS[$status])) {
                $where[] = 'q.status = ?';
                $params[] = $status;
            } else {
                $status = 'alle';
                $where[] = '1 = 1';
            }
            if ($q !== '') {
                $where[] = '(q.number LIKE ? OR q.title LIKE ? OR q.recipient LIKE ? OR c.name LIKE ?)';
                array_push($params, ...array_fill(0, 4, "%$q%"));
            }
            $rows = Db::all(
                'SELECT q.id, q.number, q.status, q.title, q.recipient, q.quote_date, q.valid_until, q.gross_total, q.net_total, q.sent_at, c.name AS customer_name, o.number AS order_number, o.id AS order_id
                 FROM quotes q LEFT JOIN customers c ON c.id = q.customer_id LEFT JOIN orders o ON o.quote_id = q.id
                 WHERE ' . implode(' AND ', $where) . ' ORDER BY q.id DESC LIMIT 300',
                $params
            );
            $sums = Db::one("SELECT COUNT(*) AS n, COALESCE(SUM(net_total), 0) AS net FROM quotes WHERE status = 'sent'") ?? ['n' => 0, 'net' => 0];
            View::render('sales/quotes', ['rows' => $rows, 'status' => $status, 'q' => $q, 'openSum' => $sums], 'Angebote');
        });

        $router->get('/angebote/neu', function (): void {
            Auth::require('staff');
            $quote = [
                'title' => '', 'recipient' => '', 'email' => '', 'customer_id' => null, 'inquiry_id' => null,
                'quote_date' => date('Y-m-d'), 'valid_until' => S::defaultValidUntil(),
                'intro' => Company::get('quote.intro'), 'closing' => Company::get('quote.closing'),
            ];
            $items = [];
            $inqId = (int) Http::query('anfrage');
            $custId = (int) Http::query('kunde');
            if ($inqId > 0 && ($inq = Db::one('SELECT * FROM inquiries WHERE id = ?', [$inqId]))) {
                $quote['inquiry_id'] = $inqId;
                $quote['title'] = (string) $inq['subject'];
                $quote['email'] = (string) $inq['email'];
                $custId = $custId ?: (int) $inq['customer_id'];
                $quote['recipient'] = implode("\n", array_filter([(string) $inq['company'], (string) $inq['name']]));
                if ($inq['product_id']) {
                    foreach (PriceList::options() as $o) {
                        if ($o['product_id'] === (int) $inq['product_id']) {
                            $price = PriceList::fromTiers($o['tiers'], 1);
                            $items[] = ['product_id' => $o['product_id'], 'description' => $o['name'], 'quantity' => 1, 'unit' => $o['unit'], 'unit_price' => $price ?? '', 'discount_pct' => 0, 'tax_rate' => Company::taxRate()];
                            break;
                        }
                    }
                }
            }
            if ($custId > 0 && ($c = Db::one('SELECT * FROM customers WHERE id = ?', [$custId]))) {
                $quote['customer_id'] = $custId;
                $quote['recipient'] = implode("\n", array_filter([(string) $c['name'], $c['contact_person'] ? 'z. H. ' . $c['contact_person'] : '', (string) $c['address']]));
                $quote['email'] = $quote['email'] ?: (string) $c['email'];
            }
            $this->quoteForm(null, $quote, $items, '');
        });

        $router->post('/angebote/neu', function (): void {
            Auth::require('staff');
            [$in, $rows] = $this->quoteInput();
            try {
                $id = S::saveQuote(null, $in, $rows, Auth::id());
            } catch (SalesException $e) {
                $this->quoteForm(null, $in, $rows, $e->getMessage());
                return;
            }
            Session::flash('ok', 'Angebot angelegt. Prüfen Sie das PDF und senden Sie es dann an den Kunden.');
            Http::redirect("/angebote/$id");
        });

        $router->get('/angebote/{id}', function (int $id): void {
            Auth::require('viewer');
            $q = $this->quote($id);
            View::render('sales/quote', [
                'quote' => $q,
                'items' => S::items($id),
                'taxes' => S::taxBreakdown($id),
                'publicUrl' => S::publicUrl($q),
            ], (string) $q['number']);
        });

        $router->get('/angebote/{id}/pdf', function (int $id): void {
            Auth::require('viewer');
            $q = $this->quote($id);
            $pdf = QuotePdf::render($id);
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="' . $q['number'] . '.pdf"');
            header('Content-Length: ' . strlen($pdf));
            echo $pdf;
        });

        $router->get('/angebote/{id}/bearbeiten', function (int $id): void {
            Auth::require('staff');
            $q = $this->quote($id);
            if (in_array($q['status'], ['accepted', 'declined'], true)) {
                Session::flash('warn', 'Entschiedene Angebote lassen sich nicht mehr ändern. Mit „Kopieren“ entsteht ein neuer Entwurf.');
                Http::redirect("/angebote/$id");
            }
            $this->quoteForm($id, $q, S::items($id), '');
        });

        $router->post('/angebote/{id}/bearbeiten', function (int $id): void {
            Auth::require('staff');
            $this->quote($id);
            [$in, $rows] = $this->quoteInput();
            try {
                S::saveQuote($id, $in, $rows, Auth::id());
            } catch (SalesException $e) {
                $this->quoteForm($id, $in + ['number' => $this->quote($id)['number']], $rows, $e->getMessage());
                return;
            }
            Session::flash('ok', 'Angebot gespeichert.');
            Http::redirect("/angebote/$id");
        });

        $this->action($router, '/angebote/{id}/senden', function (int $id): string {
            S::send($id, Http::post('email'), Auth::id());
            return 'Angebot gesendet.';
        }, '/angebote/');
        $this->action($router, '/angebote/{id}/annehmen', function (int $id): string {
            $orderId = S::decide($id, true, Http::post('note'), Auth::id());
            return 'Angebot als angenommen markiert. Auftrag ' . Db::value('SELECT number FROM orders WHERE id = ?', [$orderId]) . ' wurde angelegt.';
        }, '/angebote/');
        $this->action($router, '/angebote/{id}/ablehnen', function (int $id): string {
            S::decide($id, false, Http::post('note'), Auth::id());
            return 'Angebot als abgelehnt markiert.';
        }, '/angebote/');

        $router->post('/angebote/{id}/kopieren', function (int $id): void {
            Auth::require('staff');
            $this->quote($id);
            $new = S::copyQuote($id, Auth::id());
            Session::flash('ok', 'Kopie als neuer Entwurf angelegt.');
            Http::redirect("/angebote/$new/bearbeiten");
        });
    }

    private function orderRoutes(Router $router): void
    {
        $router->get('/auftraege', function (): void {
            Auth::require('viewer');
            $status = Http::query('status', 'offen');
            $where = $status === 'offen' ? "o.status IN ('open', 'in_progress')" : (isset(S::ORDER_STATUS[$status]) ? 'o.status = ?' : '1 = 1');
            $params = isset(S::ORDER_STATUS[$status]) ? [$status] : [];
            if (!isset(S::ORDER_STATUS[$status]) && $status !== 'offen') {
                $status = 'alle';
            }
            $rows = Db::all(
                "SELECT o.*, c.name AS customer_name, q.number AS quote_number, u.name AS assigned_name
                 FROM orders o LEFT JOIN customers c ON c.id = o.customer_id LEFT JOIN quotes q ON q.id = o.quote_id LEFT JOIN users u ON u.id = o.assigned_to
                 WHERE $where ORDER BY o.due_date IS NULL, o.due_date, o.id DESC LIMIT 300",
                $params
            );
            View::render('sales/orders', ['rows' => $rows, 'status' => $status], 'Aufträge');
        });

        $router->get('/auftraege/neu', function (): void {
            Auth::require('staff');
            $this->orderForm(null, ['title' => '', 'status' => 'open', 'customer_id' => (int) Http::query('kunde') ?: null, 'net_total' => '', 'gross_total' => '', 'due_date' => '', 'assigned_to' => null, 'notes' => '', 'inquiry_id' => null], '');
        });

        $router->post('/auftraege/neu', function (): void {
            Auth::require('staff');
            $in = $this->orderInput();
            try {
                $id = S::saveOrder(null, $in, Auth::id());
            } catch (SalesException $e) {
                $this->orderForm(null, $in, $e->getMessage());
                return;
            }
            Session::flash('ok', 'Auftrag angelegt.');
            Http::redirect("/auftraege/$id");
        });

        $router->get('/auftraege/{id}', function (int $id): void {
            Auth::require('viewer');
            $o = $this->order($id);
            $this->orderForm($id, $o, '');
        });

        $router->post('/auftraege/{id}', function (int $id): void {
            Auth::require('staff');
            $o = $this->order($id);
            $in = $this->orderInput() + ['inquiry_id' => $o['inquiry_id']];
            try {
                S::saveOrder($id, $in, Auth::id());
            } catch (SalesException $e) {
                $this->orderForm($id, $in + $o, $e->getMessage());
                return;
            }
            Session::flash('ok', 'Auftrag gespeichert.');
            Http::redirect("/auftraege/$id");
        });
    }

    /** POST mit Meldung und Rücksprung. */
    private function action(Router $router, string $pattern, callable $fn, string $back): void
    {
        $router->post($pattern, function (int $id) use ($fn, $back): void {
            Auth::require('staff');
            $this->quote($id);
            try {
                Session::flash('ok', $fn($id));
            } catch (SalesException $e) {
                Session::flash('error', $e->getMessage());
            }
            Http::redirect($back . $id);
        });
    }

    /** @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} */
    private function quoteInput(): array
    {
        $in = [];
        foreach (['title', 'email', 'customer_id', 'inquiry_id', 'quote_date', 'valid_until'] as $f) {
            $in[$f] = Http::post($f);
        }
        foreach (['recipient', 'intro', 'closing'] as $f) {
            $in[$f] = (string) ($_POST[$f] ?? '');
        }
        $rows = [];
        $raw = $_POST['items'] ?? [];
        if (is_array($raw)) {
            foreach ($raw as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $row = [];
                foreach (['product_id', 'description', 'quantity', 'unit', 'unit_price', 'discount_pct', 'tax_rate'] as $f) {
                    $row[$f] = is_string($r[$f] ?? null) ? $r[$f] : '';
                }
                $rows[] = $row;
            }
        }
        return [$in, $rows];
    }

    /** @return array<string, mixed> */
    private function orderInput(): array
    {
        $in = [];
        foreach (['title', 'status', 'customer_id', 'net_total', 'gross_total', 'due_date', 'assigned_to'] as $f) {
            $in[$f] = Http::post($f);
        }
        $in['notes'] = (string) ($_POST['notes'] ?? '');
        return $in;
    }

    /** @param array<string, mixed> $quote @param list<array<string, mixed>> $items */
    private function quoteForm(?int $id, array $quote, array $items, string $error): void
    {
        View::render('sales/quote_form', [
            'id' => $id,
            'quote' => $quote,
            'items' => $items,
            'error' => $error,
            'customers' => Db::all('SELECT id, name FROM customers ORDER BY name'),
            'inquiries' => Db::all("SELECT id, number, subject FROM inquiries WHERE status <> 'spam' ORDER BY received_at DESC LIMIT 100"),
            'products' => PriceList::options(),
            'taxRate' => Company::taxRate(),
            'small' => $id === null ? Company::smallBusiness() : (bool) $this->quote($id)['small_business'],
        ], $id ? 'Angebot bearbeiten' : 'Neues Angebot');
    }

    /** @param array<string, mixed> $order */
    private function orderForm(?int $id, array $order, string $error): void
    {
        View::render('sales/order', [
            'id' => $id,
            'o' => $order,
            'error' => $error,
            'customers' => Db::all('SELECT id, name FROM customers ORDER BY name'),
            'users' => Db::all('SELECT id, name FROM users WHERE active = 1 ORDER BY name'),
        ], $id ? (string) $order['number'] : 'Neuer Auftrag');
    }

    /** @return array<string, mixed> */
    private function quote(int $id): array
    {
        try {
            return S::quote($id);
        } catch (SalesException) {
            http_response_code(404);
            exit('Angebot nicht gefunden.');
        }
    }

    /** @return array<string, mixed> */
    private function order(int $id): array
    {
        try {
            return S::order($id);
        } catch (SalesException) {
            http_response_code(404);
            exit('Auftrag nicht gefunden.');
        }
    }
}

<?php
declare(strict_types=1);

namespace Admincenter\Modules\Licenses;

use Admincenter\Core\Auth;
use Admincenter\Core\Db;
use Admincenter\Core\Http;
use Admincenter\Core\Module;
use Admincenter\Core\Router;
use Admincenter\Core\Session;
use Admincenter\Core\View;
use Admincenter\Licensing\LicenseException;
use Admincenter\Licensing\LicenseService;
use Admincenter\Licensing\ProductModules;

final class LicensesModule implements Module
{
    public function menu(): array
    {
        return [['label' => 'Lizenzen', 'path' => '/lizenzen', 'order' => 10, 'role' => 'viewer']];
    }

    public function routes(Router $router): void
    {
        $router->get('/lizenzen', function (): void {
            Auth::require('viewer');
            $where = ['1=1'];
            $params = [];
            if (($p = (int) Http::query('produkt')) > 0) {
                $where[] = 'p.product_id = ?';
                $params[] = $p;
            }
            if (($q = Http::query('q')) !== '') {
                $where[] = '(c.name LIKE ? OR EXISTS (SELECT 1 FROM licenses l2 WHERE l2.package_id = p.id AND l2.email LIKE ?))';
                $params[] = "%$q%";
                $params[] = "%$q%";
            }
            $rows = Db::all(
                "SELECT p.*, c.name AS customer_name, pr.name AS product_name,
                        (SELECT COUNT(*) FROM licenses l WHERE l.package_id = p.id AND l.status <> 'revoked') AS used
                 FROM license_packages p
                 JOIN customers c ON c.id = p.customer_id
                 JOIN products pr ON pr.id = p.product_id
                 WHERE " . implode(' AND ', $where) . ' ORDER BY p.id DESC',
                $params
            );
            View::render('licenses/index', [
                'rows' => $rows,
                'products' => Db::all('SELECT id, name FROM products ORDER BY name'),
                'q' => $q,
                'produkt' => $p,
            ], 'Lizenzen');
        });

        $router->get('/lizenzen/neu', function (): void {
            Auth::require('staff');
            $this->form(['customer_id' => (int) Http::query('kunde'), 'seats' => 1, 'max_activations' => 3, 'edition' => 'STANDARD']);
        });

        $router->post('/lizenzen/neu', function (): void {
            Auth::require('staff');
            $seats = Http::post('seats') === 'frei' ? (int) Http::post('seats_custom') : (int) Http::post('seats');
            $in = [
                'customer_id' => (int) Http::post('customer_id'),
                'product_id' => (int) Http::post('product_id'),
                'seats' => $seats,
                'emails' => Http::post('emails'),
                'edition' => Http::post('edition', 'STANDARD'),
                'valid_from' => Http::post('valid_from'),
                'valid_until' => Http::post('valid_until'),
                'max_activations' => (int) Http::post('max_activations', '3'),
                'note' => Http::post('note'),
                'modules' => self::postedModules((int) Http::post('product_id')),
                'max_users' => Http::post('max_users'),
            ];
            try {
                $res = LicenseService::createPackage(
                    $in['customer_id'],
                    $in['product_id'],
                    $in['seats'],
                    LicenseService::parseEmailList($in['emails']),
                    $in['edition'],
                    $in['valid_from'] ?: null,
                    $in['valid_until'] ?: null,
                    $in['max_activations'],
                    $in['note'],
                    $in['modules'],
                    ProductModules::maxUsers($in['max_users'])
                );
            } catch (LicenseException $e) {
                $this->form($in, $e->getMessage());
                return;
            }
            $this->showIssued($res['package_id'], $res['keys'], Http::post('send') === '1');
        });

        $router->get('/lizenzen/{id}', function (int $id): void {
            Auth::require('viewer');
            $pkg = $this->package($id);
            $licenses = Db::all('SELECT * FROM licenses WHERE package_id = ? ORDER BY status, email', [$id]);
            $activations = [];
            foreach (Db::all(
                'SELECT a.* FROM activations a JOIN licenses l ON l.id = a.license_id WHERE l.package_id = ? ORDER BY a.last_seen_at DESC',
                [$id]
            ) as $a) {
                $activations[(int) $a['license_id']][] = $a;
            }
            View::render('licenses/show', [
                'pkg' => $pkg,
                'licenses' => $licenses,
                'activations' => $activations,
                'used' => LicenseService::usedSeats($id),
            ], 'Lizenzpaket #' . $id);
        });

        $router->post('/lizenzen/{id}/bearbeiten', function (int $id): void {
            Auth::require('staff');
            $this->package($id);
            $pkg = $this->package($id);
            $this->attempt(static function () use ($id, $pkg): void {
                LicenseService::updatePackage(
                    $id,
                    (int) Http::post('seats'),
                    Http::post('valid_until') ?: null,
                    Http::post('status'),
                    (int) Http::post('max_activations'),
                    Http::post('note')
                );
                if (ProductModules::forProduct((int) $pkg['product_id']) !== []) {
                    LicenseService::setModules($id, self::postedModules((int) $pkg['product_id']), ProductModules::maxUsers(Http::post('max_users')));
                }
            }, 'Paket gespeichert.');
            Http::redirect("/lizenzen/$id");
        });

        $router->post('/lizenzen/{id}/vergeben', function (int $id): void {
            Auth::require('staff');
            $this->package($id);
            $keys = [];
            try {
                foreach (LicenseService::parseEmailList(Http::post('emails')) as $email) {
                    $keys[LicenseService::cleanEmail($email)] = LicenseService::addLicense($id, $email);
                }
            } catch (LicenseException $e) {
                Session::flash('error', $e->getMessage());
            }
            if ($keys === []) {
                if (Http::post('emails') === '') {
                    Session::flash('error', 'Bitte mindestens eine E-Mail-Adresse angeben.');
                }
                Http::redirect("/lizenzen/$id");
            }
            $this->showIssued($id, $keys, Http::post('send') === '1');
        });

        $router->post('/lizenz/{id}/neu-ausstellen', function (int $id): void {
            Auth::require('staff');
            $lic = $this->licenseOr404($id);
            try {
                $key = LicenseService::reissue($id);
            } catch (LicenseException $e) {
                Session::flash('error', $e->getMessage());
                Http::redirect('/lizenzen/' . $lic['package_id']);
            }
            $this->showIssued((int) $lic['package_id'], [(string) $lic['email'] => $key], Http::post('send') === '1');
        });

        $router->post('/lizenz/{id}/uebertragen', function (int $id): void {
            Auth::require('staff');
            $lic = $this->licenseOr404($id);
            try {
                $key = LicenseService::transfer($id, Http::post('email'));
            } catch (LicenseException $e) {
                Session::flash('error', $e->getMessage());
                Http::redirect('/lizenzen/' . $lic['package_id']);
            }
            $new = LicenseService::license($id);
            $this->showIssued((int) $lic['package_id'], [(string) $new['email'] => $key], Http::post('send') === '1');
        });

        $router->post('/lizenz/{id}/status', function (int $id): void {
            Auth::require('staff');
            $lic = $this->licenseOr404($id);
            $this->attempt(static fn () => LicenseService::setStatus($id, Http::post('status')), 'Status geändert.');
            Http::redirect('/lizenzen/' . $lic['package_id']);
        });

        $router->post('/aktivierung/{id}/entfernen', function (int $id): void {
            Auth::require('staff');
            $pkgId = (int) Db::value('SELECT l.package_id FROM activations a JOIN licenses l ON l.id = a.license_id WHERE a.id = ?', [$id]);
            $this->attempt(static fn () => LicenseService::removeActivation($id), 'Gerät entfernt. Der Platz ist wieder frei.');
            Http::redirect($pkgId > 0 ? "/lizenzen/$pkgId" : '/lizenzen');
        });
    }

    /** Angehakte Module für ein Produkt (Formularfeld modules[<produkt-id>][]). @return list<string> */
    private static function postedModules(int $productId): array
    {
        $all = $_POST['modules'] ?? [];
        $sel = is_array($all) && is_array($all[$productId] ?? null) ? $all[$productId] : [];
        return array_values(array_filter($sel, 'is_string'));
    }

    /** Klartext-Schlüssel genau einmal anzeigen, optional sofort per E-Mail senden. @param array<string, string> $keys */
    private function showIssued(int $packageId, array $keys, bool $send): void
    {
        $sent = [];
        if ($send) {
            foreach ($keys as $email => $key) {
                $licId = (int) Db::value('SELECT id FROM licenses WHERE package_id = ? AND email = ?', [$packageId, $email]);
                try {
                    $sent[$email] = LicenseService::sendKey($licId, $key);
                } catch (\Throwable $e) {
                    error_log((string) $e);
                    $sent[$email] = false;
                }
            }
        }
        $licenseIds = [];
        foreach (array_keys($keys) as $email) {
            $licenseIds[$email] = (int) Db::value('SELECT id FROM licenses WHERE package_id = ? AND email = ?', [$packageId, $email]);
        }
        View::render('licenses/issued', [
            'pkg' => $this->package($packageId),
            'keys' => $keys,
            'sent' => $sent,
            'send' => $send,
            'licenseIds' => $licenseIds,
        ], 'Lizenzschlüssel');
    }

    /** @param array<string, mixed> $values */
    private function form(array $values, string $error = ''): void
    {
        View::render('licenses/form', [
            'v' => $values,
            'error' => $error,
            'customers' => Db::all('SELECT id, name FROM customers ORDER BY name'),
            'products' => Db::all('SELECT id, name, code, modules FROM products WHERE active = 1 ORDER BY name'),
        ], 'Neues Lizenzpaket');
    }

    private function attempt(callable $fn, string $okMessage): void
    {
        try {
            $fn();
            Session::flash('ok', $okMessage);
        } catch (LicenseException $e) {
            Session::flash('error', $e->getMessage());
        }
    }

    /** @return array<string, mixed> */
    private function package(int $id): array
    {
        $pkg = Db::one(
            'SELECT p.*, c.name AS customer_name, pr.name AS product_name, pr.code AS product_code, pr.modules AS product_modules
             FROM license_packages p JOIN customers c ON c.id = p.customer_id JOIN products pr ON pr.id = p.product_id
             WHERE p.id = ?',
            [$id]
        );
        if ($pkg === null) {
            http_response_code(404);
            exit('Lizenzpaket nicht gefunden.');
        }
        return $pkg;
    }

    /** @return array<string, mixed> */
    private function licenseOr404(int $id): array
    {
        $lic = Db::one('SELECT * FROM licenses WHERE id = ?', [$id]);
        if ($lic === null) {
            http_response_code(404);
            exit('Lizenz nicht gefunden.');
        }
        return $lic;
    }
}

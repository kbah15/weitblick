<?php
declare(strict_types=1);

namespace Admincenter\Modules\Products;

use Admincenter\Core\Audit;
use Admincenter\Core\Auth;
use Admincenter\Core\Db;
use Admincenter\Core\Http;
use Admincenter\Core\Module;
use Admincenter\Core\Router;
use Admincenter\Core\Session;
use Admincenter\Core\View;
use Admincenter\Licensing\LicenseException;
use Admincenter\Licensing\ProductModules;
use Admincenter\Sales\PriceList;
use Admincenter\Sales\SalesException;

/** WEITBLICK-Produkte, für die Lizenzen vergeben werden. A.R.I.S. wird bewusst nicht angelegt. */
final class ProductsModule implements Module
{
    public function menu(): array
    {
        return [['label' => 'Produkte', 'path' => '/produkte', 'order' => 40, 'role' => 'viewer']];
    }

    public function routes(Router $router): void
    {
        $router->get('/produkte', function (): void {
            Auth::require('viewer');
            $rows = Db::all(
                "SELECT pr.*, (SELECT COUNT(*) FROM license_packages p WHERE p.product_id = pr.id) AS packages,
                        (SELECT COUNT(*) FROM licenses l JOIN license_packages p ON p.id = l.package_id WHERE p.product_id = pr.id AND l.status = 'active') AS licenses
                 FROM products pr ORDER BY pr.name"
            );
            View::render('products/index', ['rows' => $rows, 'error' => ''], 'Produkte');
        });

        $router->post('/produkte', function (): void {
            Auth::require('admin');
            $code = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', Http::post('code')) ?? '');
            $name = Http::post('name');
            if ($code === '' || $name === '') {
                Session::flash('error', 'Produktcode und Name sind Pflicht.');
            } elseif (in_array($code, ['ARIS', 'A.R.I.S.'], true)) {
                Session::flash('error', 'A.R.I.S. ist von der Lizenzvergabe ausgenommen.');
            } elseif (Db::value('SELECT id FROM products WHERE code = ?', [$code]) !== null) {
                Session::flash('error', 'Diesen Produktcode gibt es schon.');
            } else {
                $id = Db::insert('products', [
                    'code' => $code,
                    'name' => $name,
                    'description' => Http::post('description') ?: null,
                    'active' => 1,
                    'created_at' => Db::now(),
                ]);
                Audit::log('produkt_angelegt', 'product', $id, $code);
                Session::flash('ok', "Produkt $name angelegt.");
            }
            Http::redirect('/produkte');
        });

        $router->get('/produkte/{id}/preise', function (int $id): void {
            Auth::require('viewer');
            $this->prices($this->product($id), PriceList::tiers($id), null, '');
        });

        $router->post('/produkte/{id}/preise', function (int $id): void {
            Auth::require('admin');
            $p = $this->product($id);
            $rows = is_array($_POST['prices'] ?? null) ? array_values($_POST['prices']) : [];
            $fee = Http::post('setup_fee');
            try {
                PriceList::save($id, $rows, $fee);
            } catch (SalesException $e) {
                $this->prices($p, $rows, $fee, $e->getMessage());
                return;
            }
            Audit::log('preise_geaendert', 'product', $id, (string) $p['code']);
            Session::flash('ok', 'Preisliste für ' . $p['name'] . ' gespeichert.');
            Http::redirect('/produkte/' . $id . '/preise');
        });

        $router->post('/produkte/{id}/module', function (int $id): void {
            Auth::require('admin');
            $p = $this->product($id);
            try {
                $catalog = ProductModules::normalizeCatalog(Http::post('modules'));
            } catch (LicenseException $e) {
                Session::flash('error', $e->getMessage());
                Http::redirect('/produkte');
            }
            Db::run('UPDATE products SET modules = ? WHERE id = ?', [$catalog === '' ? null : $catalog, $id]);
            Audit::log('produkt_module', 'product', $id, (string) $p['code'] . ': ' . count(ProductModules::parse($catalog)) . ' Module');
            Session::flash('ok', 'Module für ' . $p['name'] . ' gespeichert.');
            Http::redirect('/produkte');
        });

        $router->post('/produkte/{id}/aktiv', function (int $id): void {
            Auth::require('admin');
            $p = Db::one('SELECT * FROM products WHERE id = ?', [$id]);
            if ($p !== null) {
                $active = (int) $p['active'] === 1 ? 0 : 1;
                Db::run('UPDATE products SET active = ? WHERE id = ?', [$active, $id]);
                Audit::log($active ? 'produkt_aktiviert' : 'produkt_deaktiviert', 'product', $id, (string) $p['code']);
            }
            Http::redirect('/produkte');
        });
    }

    /** @return array<string, mixed> */
    private function product(int $id): array
    {
        $p = Db::one('SELECT * FROM products WHERE id = ?', [$id]);
        if ($p === null) {
            http_response_code(404);
            exit('Produkt nicht gefunden.');
        }
        return $p;
    }

    /**
     * @param array<string, mixed> $p
     * @param list<array<string, mixed>> $rows
     */
    private function prices(array $p, array $rows, ?string $fee, string $error): void
    {
        View::render('products/prices', [
            'p' => $p,
            'rows' => $rows,
            'fee' => $fee ?? ($p['setup_fee'] !== null ? (string) $p['setup_fee'] : ''),
            'error' => $error,
        ], $p['name'] . ' · Preise');
    }
}

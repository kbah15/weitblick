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
}

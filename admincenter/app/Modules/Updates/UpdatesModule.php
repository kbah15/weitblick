<?php
declare(strict_types=1);

namespace Admincenter\Modules\Updates;

use Admincenter\Core\Auth;
use Admincenter\Core\Db;
use Admincenter\Core\Http;
use Admincenter\Core\Module;
use Admincenter\Core\Router;
use Admincenter\Core\Session;
use Admincenter\Core\View;
use Admincenter\Updates\UpdateException;
use Admincenter\Updates\UpdateService as U;

/** Updates für installierte Produkte ankündigen und ausliefern (ab 1.8.0). */
final class UpdatesModule implements Module
{
    public function menu(): array
    {
        return [['label' => 'Updates', 'path' => '/updates', 'order' => 45, 'role' => 'staff']];
    }

    public function routes(Router $router): void
    {
        $router->get('/updates', function (): void {
            Auth::require('staff');
            $products = Db::all('SELECT * FROM products ORDER BY name');
            $releases = Db::all(
                'SELECT r.*, p.name AS product_name, p.code AS product_code FROM releases r JOIN products p ON p.id = r.product_id ORDER BY r.created_at DESC, r.id DESC'
            );
            $spread = [];
            $latest = [];
            foreach ($products as $p) {
                $spread[(int) $p['id']] = U::versionSpread((int) $p['id']);
            }
            foreach ($releases as $r) {
                if (in_array(U::effectiveStatus($r), ['released'], true)) {
                    $pid = (int) $r['product_id'];
                    if (!isset($latest[$pid]) || U::compare((string) $r['version'], (string) $latest[$pid]) > 0) {
                        if (!U::isTestVersion((string) $r['version'])) {
                            $latest[$pid] = (string) $r['version'];
                        }
                    }
                }
            }
            View::render('updates/index', ['products' => $products, 'releases' => $releases, 'spread' => $spread, 'latest' => $latest], 'Updates');
        });

        $router->get('/updates/neu', function (): void {
            Auth::require('admin');
            $this->form(['product_id' => (int) Http::query('produkt'), 'kind' => 'funktion', 'priority' => 'normal', 'rollout_percent' => 100], null, '');
        });

        $router->post('/updates/neu', function (): void {
            Auth::require('admin');
            try {
                [$path, $move] = $this->incomingFile();
                $id = U::create($_POST, $path, Auth::id(), $move);
            } catch (UpdateException $e) {
                $this->form($_POST, null, $e->getMessage());
                return;
            }
            Session::flash('ok', 'Update ' . U::label($id) . ' als Entwurf angelegt. Prüfen, dann ankündigen oder freigeben.');
            Http::redirect('/updates/' . $id);
        });

        $router->get('/updates/{id}', function (int $id): void {
            Auth::require('staff');
            $r = $this->release($id);
            View::render('updates/show', [
                'r' => $r,
                'effective' => U::effectiveStatus($r),
                'counts' => U::counts($id),
                'installs' => U::installations((int) $r['product_id'], $id),
                'recipients' => count(U::recipients($id)),
            ], $r['product_name'] . ' ' . $r['version']);
        });

        $router->get('/updates/{id}/bearbeiten', function (int $id): void {
            Auth::require('admin');
            $r = $this->release($id);
            $v = $r;
            $v['available_at'] = $r['available_at'] ? date('Y-m-d\TH:i', (int) strtotime($r['available_at'] . ' UTC')) : '';
            $this->form($v, $r, '');
        });

        $router->post('/updates/{id}/bearbeiten', function (int $id): void {
            Auth::require('admin');
            $r = $this->release($id);
            try {
                U::update($id, $_POST);
                if ($r['status'] === 'draft') {
                    [$path, $move] = $this->incomingFile(false);
                    if ($path !== null) {
                        U::replaceFile($id, $path, $move);
                    }
                }
            } catch (UpdateException $e) {
                $this->form($_POST + $r, $r, $e->getMessage());
                return;
            }
            Session::flash('ok', 'Gespeichert.');
            Http::redirect('/updates/' . $id);
        });

        $router->post('/updates/{id}/status', function (int $id): void {
            Auth::require('admin');
            $this->release($id);
            try {
                match (Http::post('action')) {
                    'announce' => U::announce($id),
                    'release' => U::release($id),
                    'withdraw' => U::withdraw($id),
                    default => throw new UpdateException('Unbekannte Aktion.'),
                };
                $msg = [
                    'announce' => 'Angekündigt. Die Installationen sehen das Update bei ihrer nächsten Abfrage (spätestens nach ' . U::CHECK_HOURS . ' Stunden).',
                    'release' => 'Freigegeben. Die Installationen bekommen das Update bei ihrer nächsten Abfrage angeboten.',
                    'withdraw' => 'Zurückgezogen. Das Update wird nicht mehr angeboten.',
                ][Http::post('action')];
                Session::flash('ok', $msg);
            } catch (UpdateException $e) {
                Session::flash('error', $e->getMessage());
            }
            Http::redirect('/updates/' . $id);
        });

        $router->post('/updates/{id}/mail', function (int $id): void {
            Auth::require('admin');
            $this->release($id);
            try {
                $res = U::sendAnnouncement($id);
                Session::flash($res['failed'] ? 'warn' : 'ok', sprintf('Ankündigung an %d Lizenznehmer gesendet.', $res['sent']) . ($res['failed'] ? sprintf(' %d konnten nicht gesendet werden.', $res['failed']) : ''));
            } catch (UpdateException $e) {
                Session::flash('error', $e->getMessage());
            }
            Http::redirect('/updates/' . $id);
        });

        $router->post('/updates/{id}/loeschen', function (int $id): void {
            Auth::require('admin');
            try {
                U::delete($id);
                Session::flash('ok', 'Entwurf gelöscht.');
                Http::redirect('/updates');
            } catch (UpdateException $e) {
                Session::flash('error', $e->getMessage());
                Http::redirect('/updates/' . $id);
            }
        });
    }

    /**
     * Hochgeladene Datei oder Datei aus storage/releases/eingang/.
     * @return array{0: string|null, 1: bool} Pfad und ob verschoben werden darf
     */
    private function incomingFile(bool $required = true): array
    {
        $up = $_FILES['file'] ?? null;
        if (is_array($up) && ($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if ($up['error'] === UPLOAD_ERR_INI_SIZE || $up['error'] === UPLOAD_ERR_FORM_SIZE) {
                throw new UpdateException('Die Datei ist größer als der Server beim Hochladen erlaubt (' . ini_get('upload_max_filesize') . '). Bitte per FTP nach storage/releases/eingang/ laden und unten auswählen.');
            }
            if ($up['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string) $up['tmp_name'])) {
                throw new UpdateException('Hochladen fehlgeschlagen (Fehler ' . (int) $up['error'] . ').');
            }
            return [(string) $up['tmp_name'], true];
        }
        $inbox = basename(Http::post('inbox'));
        if ($inbox !== '' && $inbox !== '.' && $inbox !== '..') {
            $path = U::inboxDir() . '/' . $inbox;
            if (!is_file($path)) {
                throw new UpdateException('Die Datei im Eingang gibt es nicht mehr.');
            }
            return [$path, true];
        }
        return [null, false];
    }

    /** @return list<string> */
    public static function inboxFiles(): array
    {
        $files = glob(U::inboxDir() . '/*.zip') ?: [];
        return array_map('basename', $files);
    }

    /** @return array<string, mixed> */
    private function release(int $id): array
    {
        try {
            return U::get($id);
        } catch (UpdateException) {
            http_response_code(404);
            exit('Update nicht gefunden.');
        }
    }

    /**
     * @param array<string, mixed> $v
     * @param array<string, mixed>|null $r
     */
    private function form(array $v, ?array $r, string $error): void
    {
        View::render('updates/form', [
            'v' => $v,
            'r' => $r,
            'error' => $error,
            'products' => Db::all('SELECT id, code, name FROM products WHERE active = 1 ORDER BY name'),
            'inbox' => self::inboxFiles(),
            'maxUpload' => (string) ini_get('upload_max_filesize'),
        ], $r ? 'Update bearbeiten' : 'Neues Update');
    }
}

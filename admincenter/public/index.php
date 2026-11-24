<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use Admincenter\Core\Audit;
use Admincenter\Core\Config;
use Admincenter\Core\Migrator;
use Admincenter\Core\Http;
use Admincenter\Core\Modules;
use Admincenter\Core\Router;
use Admincenter\Core\Session;
use Admincenter\Pages\Api;
use Admincenter\Pages\AuthPages;
use Admincenter\Pages\Setup;

$path = Http::path();
$method = Http::method();

// Schnittstellen (Lizenz-API, Anfrage-Formular, Cronjob): ohne Sitzung
if (str_starts_with($path, '/api/')) {
    try {
        if (Setup::configReady() && Migrator::pending() !== []) {
            foreach (Migrator::migrate() as $name) {
                Audit::log('migration', null, null, $name);
            }
        }
    } catch (\Throwable $e) {
        error_log((string) $e);
    }
    Api::handle($method, $path);
    exit;
}

Http::securityHeaders();
header('Cache-Control: no-store');

if (!Setup::configReady()) {
    Setup::missingConfig();
    exit;
}

Session::start();

if ($path === '/einrichtung' || Setup::needed()) {
    Setup::handle($method);
    exit;
}

// Datenbank passt sich nach einem Update beim ersten Aufruf selbst an (Funktions-Schritt)
if (Migrator::pending() !== []) {
    foreach (Migrator::migrate() as $name) {
        Audit::log('migration', null, null, $name);
    }
}

if ($method === 'POST') {
    Session::checkCsrf();
}

$router = new Router();
AuthPages::routes($router);
Modules::register($router);

try {
    if (!$router->dispatch($method, $path)) {
        http_response_code(404);
        echo 'Seite nicht gefunden.';
    }
} catch (\Throwable $e) {
    error_log((string) $e);
    http_response_code(500);
    echo Config::get('debug', false) ? nl2br(htmlspecialchars((string) $e)) : 'Interner Fehler. Details stehen im Fehlerprotokoll.';
}

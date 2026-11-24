<?php
declare(strict_types=1);

/**
 * WEITBLICK Admincenter – Bootstrap.
 * Lädt Konfiguration, Autoloader und Module.
 */

define('AC_ROOT', dirname(__DIR__));
define('AC_VERSION', trim((string) @file_get_contents(AC_ROOT . '/VERSION')) ?: '0.0.0');

spl_autoload_register(static function (string $class): void {
    $prefix = 'Admincenter\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $rel = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = AC_ROOT . '/app/' . $rel . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require __DIR__ . '/helpers.php';

use Admincenter\Core\Config;

$configFile = getenv('AC_CONFIG') ?: AC_ROOT . '/config/config.php';
Config::load($configFile);

date_default_timezone_set((string) Config::get('timezone', 'Europe/Vienna'));

if (Config::get('debug', false)) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
}
ini_set('log_errors', '1');
ini_set('error_log', AC_ROOT . '/storage/logs/php-error.log');

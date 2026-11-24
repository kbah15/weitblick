<?php
declare(strict_types=1);

namespace Admincenter\Core;

final class Http
{
    public static function method(): string
    {
        return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    }

    /**
     * Web-Pfad des Ordners public/, z. B. "/admincenter/public" oder "".
     * Ohne Eintrag in config.php wird er aus dem Pfad von index.php ermittelt.
     */
    public static function base(): string
    {
        $configured = Config::get('base_path');
        if (is_string($configured) && $configured !== '') {
            return rtrim($configured, '/');
        }
        $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        $dir = rtrim(dirname($script), '/.');
        return $dir === '' || $dir === '/' ? '' : $dir;
    }

    /**
     * Schöne Adressen (/lizenzen/5) brauchen mod_rewrite. Standard ist daher
     * index.php?r=/lizenzen/5 – das funktioniert auf jedem Webhosting.
     */
    public static function prettyUrls(): bool
    {
        return (bool) Config::get('pretty_urls', false);
    }

    /** Pfad relativ zum Admincenter, z. B. "/lizenzen/5". */
    public static function path(): string
    {
        $r = $_GET['r'] ?? null;
        if (is_string($r) && $r !== '') {
            $uri = $r;
        } else {
            $uri = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
            $base = self::base();
            if ($base !== '' && str_starts_with($uri, $base)) {
                $uri = substr($uri, strlen($base));
            }
        }
        $uri = '/' . trim($uri, '/');
        return $uri === '/index.php' ? '/' : $uri;
    }

    /** Adresse einer Seite, z. B. url('/lizenzen?produkt=2'). */
    public static function url(string $path): string
    {
        if (self::prettyUrls()) {
            return self::base() . $path;
        }
        [$route, $query] = array_pad(explode('?', $path, 2), 2, '');
        $url = self::base() . '/index.php';
        if ($route !== '/' || $query !== '') {
            $url .= '?r=' . $route . ($query !== '' ? '&' . $query : '');
        }
        return $url;
    }

    /** Vollständige Adresse inkl. Server, z. B. für Links in E-Mails. */
    public static function absoluteUrl(string $path): string
    {
        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')) ?? '';
        if ($host === '') {
            return self::url($path);
        }
        return ($https ? 'https://' : 'http://') . $host . self::url($path);
    }

    /** Adresse einer echten Datei unter public/, z. B. asset('/assets/app.css'). */
    public static function asset(string $file): string
    {
        return self::base() . $file;
    }

    /** Für GET-Formulare: die Route als verstecktes Feld, weil das Formular die Query der action-Adresse verwirft. */
    public static function routeField(string $route): string
    {
        if (self::prettyUrls()) {
            return '';
        }
        return '<input type="hidden" name="r" value="' . htmlspecialchars($route, ENT_QUOTES) . '">';
    }

    public static function redirect(string $path): never
    {
        header('Location: ' . self::url($path));
        exit;
    }

    public static function ip(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public static function post(string $key, string $default = ''): string
    {
        $v = $_POST[$key] ?? $default;
        return is_string($v) ? trim($v) : $default;
    }

    public static function query(string $key, string $default = ''): string
    {
        $v = $_GET[$key] ?? $default;
        return is_string($v) ? trim($v) : $default;
    }

    /** @param array<string, mixed> $data */
    public static function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function securityHeaders(): void
    {
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; frame-ancestors 'none'; form-action 'self'");
    }
}

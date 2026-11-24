<?php
declare(strict_types=1);

namespace Admincenter\Pages;

use Admincenter\Core\Http;
use Admincenter\Core\RateLimit;
use Admincenter\Licensing\LicenseService;
use Admincenter\Licensing\Signer;

/**
 * Lizenz-API für WEITBLICK-Produkte.
 *   POST /api/v1/license/validate   – Lizenz prüfen und Installation aktivieren
 *   GET  /api/v1/public-key         – öffentlicher Schlüssel zum Prüfen der Signatur
 * Details: docs/LIZENZ-API.md
 */
final class Api
{
    public static function handle(string $method, string $path): void
    {
        header('X-Content-Type-Options: nosniff');
        try {
            if ($method === 'GET' && $path === '/api/v1/public-key') {
                Http::json(['algorithm' => 'Ed25519', 'public_key' => Signer::publicKey()]);
            }
            if ($method === 'POST' && $path === '/api/v1/license/validate') {
                self::validate();
            }
            Http::json(['error' => 'not_found'], 404);
        } catch (\Throwable $e) {
            error_log((string) $e);
            Http::json(['error' => 'server_error'], 500);
        }
    }

    private static function validate(): void
    {
        $ip = Http::ip();
        if (RateLimit::tooMany('api', $ip, 30, 15)) {
            Http::json(LicenseService::fail('rate_limited'), 429);
        }
        $raw = (string) file_get_contents('php://input');
        $in = json_decode($raw, true);
        if (!is_array($in)) {
            $in = $_POST;
        }
        $str = static fn (string $k): string => is_string($in[$k] ?? null) ? (string) $in[$k] : '';

        $result = LicenseService::validate(
            $str('product'),
            $str('email'),
            $str('license_key'),
            $str('installation_id'),
            $str('label'),
            $ip
        );
        if (!$result['valid'] && in_array($result['reason'], ['invalid_key', 'email_mismatch', 'invalid_request'], true)) {
            RateLimit::hit('api', $ip);
        }
        Http::json($result, $result['valid'] ? 200 : 403);
    }
}

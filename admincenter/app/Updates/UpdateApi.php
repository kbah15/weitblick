<?php
declare(strict_types=1);

namespace Admincenter\Updates;

use Admincenter\Core\Http;
use Admincenter\Core\RateLimit;

/**
 * Update-Schnittstelle für installierte Produkte (ab 1.8.0). Anmeldung mit der Lizenzbescheinigung.
 *   POST /api/v1/updates/check     {token, version}                     – gibt es ein Update oder eine Ankündigung?
 *   POST /api/v1/updates/download  {token, release_id}                  – ZIP der Version
 *   POST /api/v1/updates/report    {token, release_id, status, version, message} – installed | failed
 * Details: docs/UPDATES.md
 */
final class UpdateApi
{
    public static function handle(string $method, string $path): void
    {
        if ($method !== 'POST') {
            Http::json(['error' => 'method_not_allowed'], 405);
        }
        $ip = Http::ip();
        if (RateLimit::tooMany('update', $ip, 30, 15)) {
            Http::json(['error' => 'rate_limited'], 429);
        }
        $in = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($in)) {
            $in = $_POST;
        }
        $str = static fn (string $k): string => is_scalar($in[$k] ?? null) ? trim((string) $in[$k]) : '';

        $lic = UpdateService::authenticate($str('token'));
        if ($lic === null) {
            RateLimit::hit('update', $ip);
            Http::json(['error' => 'invalid_token', 'message' => 'Lizenzbescheinigung ungültig oder abgelaufen. Bitte zuerst die Lizenz online prüfen.'], 403);
        }

        match ($path) {
            '/api/v1/updates/check' => self::check($lic, $str('version')),
            '/api/v1/updates/download' => self::download($lic, (int) $str('release_id')),
            '/api/v1/updates/report' => self::report($lic, (int) $str('release_id'), $str('status'), $str('version'), $str('message')),
            default => Http::json(['error' => 'not_found'], 404),
        };
    }

    /** @param array<string, mixed> $lic */
    private static function check(array $lic, string $version): never
    {
        if (!UpdateService::validVersion($version)) {
            Http::json(['error' => 'invalid_version', 'message' => 'Bitte die installierte Version mitschicken, z. B. 1.3.0.'], 422);
        }
        UpdateService::seen((int) $lic['license_id'], (string) $lic['installation_id'], $version);
        $offer = UpdateService::offer($lic, $version);
        if ($offer['update'] !== null) {
            UpdateService::track($offer['update']['release_id'], $lic, 'notified', $version);
        }
        Http::json([
            'product' => $lic['product'],
            'current' => $version,
            'update_available' => $offer['update'] !== null,
            'update' => $offer['update'],
            'announcement' => $offer['announcement'],
            'blocked' => $offer['blocked'],
            'check_again_hours' => UpdateService::CHECK_HOURS,
        ]);
    }

    /** @param array<string, mixed> $lic */
    private static function download(array $lic, int $releaseId): never
    {
        $r = null;
        try {
            $r = UpdateService::get($releaseId);
        } catch (UpdateException) {
        }
        // Nur ausliefern, was dieser Installation auch angeboten würde
        if ($r === null || $r['product_code'] !== $lic['product'] || UpdateService::effectiveStatus($r) !== 'released'
            || !UpdateService::inRollout($r, (string) $lic['installation_id'])
            || (UpdateService::isTestVersion((string) $r['version']) && !in_array((string) ($lic['edition'] ?? ''), ['TEST', 'INTERN'], true))) {
            Http::json(['error' => 'not_available', 'message' => 'Diese Version ist für diese Installation nicht freigegeben.'], 404);
        }
        $file = UpdateService::dir() . '/' . basename((string) $r['file_name']);
        if (!$r['file_name'] || !is_file($file)) {
            Http::json(['error' => 'file_missing'], 500);
        }
        UpdateService::track($releaseId, $lic, 'downloaded');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/zip');
        header('Content-Length: ' . filesize($file));
        header('Content-Disposition: attachment; filename="' . strtolower((string) $r['product_code']) . '-' . $r['version'] . '.zip"');
        header('Cache-Control: no-store');
        header('X-Release-Sha256: ' . $r['file_sha256']);
        readfile($file);
        exit;
    }

    /** @param array<string, mixed> $lic */
    private static function report(array $lic, int $releaseId, string $status, string $version, string $message): never
    {
        if (!in_array($status, ['installed', 'failed'], true)) {
            Http::json(['error' => 'invalid_status'], 422);
        }
        $r = null;
        try {
            $r = UpdateService::get($releaseId);
        } catch (UpdateException) {
        }
        if ($r === null || $r['product_code'] !== $lic['product']) {
            Http::json(['error' => 'not_found'], 404);
        }
        UpdateService::track($releaseId, $lic, $status, '', $message);
        if ($version !== '') {
            UpdateService::seen((int) $lic['license_id'], (string) $lic['installation_id'], $version);
        }
        Http::json(['ok' => true]);
    }
}

<?php
declare(strict_types=1);

namespace Admincenter\Jarvis;

use Admincenter\Core\Http;
use Admincenter\Core\RateLimit;

/**
 * Schnittstelle für den JARVIS-Dienst (Schlüssel als „Authorization: Bearer jv_…“).
 *   GET  /api/v1/jarvis/status      – Verbindung prüfen
 *   GET  /api/v1/jarvis/briefing    – Tagesbriefing (Termine, Anfragen, Angebote, Aufträge, Lizenzen, Vorschläge)
 *   GET  /api/v1/jarvis/suche?q=…   – Suche über Kunden, Anfragen, Angebote, Aufträge, Lizenzen
 *   POST /api/v1/jarvis/vorschlag   – Vorschlag ablegen (Antwortentwurf oder Notiz); wird erst nach Freigabe übernommen
 * Nur lesen und vorschlagen: JARVIS kann über diese Schnittstelle nichts senden, ändern oder löschen.
 */
final class JarvisApi
{
    public static function handle(string $method, string $path): never
    {
        header('Cache-Control: no-store');
        $ip = Http::ip();
        if (RateLimit::tooMany('jarvis', $ip, 10, 15)) {
            Http::json(['error' => 'rate_limited'], 429);
        }
        if (!JarvisService::checkToken(self::bearer())) {
            RateLimit::hit('jarvis', $ip);
            Http::json(['error' => 'unauthorized'], 401);
        }
        $ctx = ['context' => JarvisService::CONTEXT];
        if ($method === 'GET' && $path === '/api/v1/jarvis/status') {
            Http::json($ctx + ['ok' => true, 'service' => 'WEITBLICK Admincenter', 'version' => AC_VERSION]);
        }
        if ($method === 'GET' && $path === '/api/v1/jarvis/briefing') {
            $b = Briefing::build(null, true);
            foreach ($b['sections'] as &$s) {
                foreach ($s['items'] as &$it) {
                    $it['url'] = Http::absoluteUrl($it['path']);
                    unset($it['path']);
                }
                unset($it);
            }
            unset($s);
            Http::json($ctx + $b);
        }
        if ($method === 'GET' && $path === '/api/v1/jarvis/suche') {
            $q = Http::query('q');
            $rows = array_map(static function (array $r): array {
                $r['url'] = Http::absoluteUrl($r['path']);
                unset($r['path']);
                return $r;
            }, JarvisService::search($q, 10, true));
            Http::json($ctx + ['query' => $q, 'results' => $rows]);
        }
        if ($method === 'POST' && $path === '/api/v1/jarvis/vorschlag') {
            $in = json_decode((string) file_get_contents('php://input'), true);
            if (!is_array($in)) {
                Http::json(['error' => 'invalid_json', 'message' => 'Erwartet wird ein JSON-Objekt.'], 400);
            }
            try {
                $r = JarvisService::suggest($in);
            } catch (JarvisException $e) {
                Http::json(['error' => 'invalid', 'message' => $e->getMessage()], 422);
            }
            Http::json($ctx + $r + ['url' => Http::absoluteUrl('/jarvis#vorschlag-' . $r['id'])], $r['created'] ? 201 : 200);
        }
        Http::json(['error' => 'not_found'], 404);
    }

    private static function bearer(): string
    {
        $h = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if ($h === '' && function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $k => $v) {
                if (strtolower((string) $k) === 'authorization') {
                    $h = (string) $v;
                }
            }
        }
        if ($h === '') {
            // Fallback für Hoster, die den Authorization-Header verwerfen
            $h = (string) ($_SERVER['HTTP_X_JARVIS_TOKEN'] ?? '');
            return trim($h);
        }
        return preg_match('/^Bearer\s+(\S+)$/i', trim($h), $m) ? $m[1] : '';
    }
}

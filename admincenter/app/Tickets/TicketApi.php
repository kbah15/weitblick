<?php
declare(strict_types=1);

namespace Admincenter\Tickets;

use Admincenter\Core\Db;
use Admincenter\Core\Http;
use Admincenter\Core\RateLimit;

/**
 * Ticket-Schnittstelle für alle Systeme (Schlüssel je System als „Authorization: Bearer tk_…“).
 *   GET  /api/v1/tickets/status                 – Verbindung prüfen
 *   POST /api/v1/tickets                        – Ticket melden (gleiche external_ref → kein Duplikat)
 *   GET  /api/v1/tickets                        – eigene Tickets (status=offen|alle, seit=ISO-Zeit, limit)
 *   GET  /api/v1/tickets/{nummer oder ref}      – ein eigenes Ticket mit Antworten
 *   POST /api/v1/tickets/{nummer oder ref}/nachtrag – weitere Information zum Ticket
 * Ein System sieht nur seine eigenen Tickets und nie interne Notizen. Details: docs/TICKETS.md
 */
final class TicketApi
{
    public static function handle(string $method, string $path): never
    {
        header('Cache-Control: no-store');
        $ip = Http::ip();
        if (RateLimit::tooMany('tickets', $ip, 10, 15)) {
            Http::json(['error' => 'rate_limited', 'message' => 'Zu viele falsche Schlüssel. Bitte 15 Minuten warten.'], 429);
        }
        $system = TicketService::systemByKey(self::key());
        if ($system === null) {
            RateLimit::hit('tickets', $ip);
            Http::json(['error' => 'unauthorized', 'message' => 'Schlüssel fehlt, ist falsch oder das System ist deaktiviert.'], 401);
        }
        $sid = (int) $system['id'];
        $rest = trim(substr($path, strlen('/api/v1/tickets')), '/');

        if ($rest === 'status' && $method === 'GET') {
            Http::json(['ok' => true, 'service' => 'WEITBLICK Admincenter', 'version' => AC_VERSION, 'system' => ['code' => $system['code'], 'name' => $system['name']]]);
        }

        if ($rest === '' && $method === 'POST') {
            $in = self::body();
            if (RateLimit::tooMany('ticket_new', 'system:' . $sid, 60, 10)) {
                Http::json(['error' => 'rate_limited', 'message' => 'Höchstens 60 neue Tickets je 10 Minuten und System.'], 429);
            }
            try {
                $r = TicketService::create($in, $system);
            } catch (TicketException $e) {
                Http::json(['error' => 'invalid', 'message' => $e->getMessage()], 422);
            }
            if ($r['created']) {
                RateLimit::hit('ticket_new', 'system:' . $sid);
            }
            Http::json(['created' => $r['created']] + TicketService::forApi(TicketService::find($r['id'])), $r['created'] ? 201 : 200);
        }

        if ($rest === '' && $method === 'GET') {
            $where = ['system_id = ?'];
            $params = [$sid];
            if (Http::query('status', 'offen') !== 'alle') {
                $where[] = "status IN ('new', 'open', 'waiting')";
            }
            $since = Http::query('seit');
            if ($since !== '') {
                $ts = strtotime($since);
                if ($ts === false) {
                    Http::json(['error' => 'invalid', 'message' => 'seit: bitte als ISO-Zeit, z. B. 2026-11-25T08:00:00Z.'], 422);
                }
                $where[] = 'updated_at >= ?';
                $params[] = gmdate('Y-m-d H:i:s', $ts);
            }
            $limit = max(1, min(200, (int) Http::query('limit', '50')));
            $ids = Db::all('SELECT id FROM tickets WHERE ' . implode(' AND ', $where) . " ORDER BY updated_at DESC LIMIT $limit", $params);
            $list = array_map(static function (array $r): array {
                $t = TicketService::forApi(TicketService::find((int) $r['id']));
                $t['events'] = count($t['events']);
                return $t;
            }, $ids);
            Http::json(['tickets' => $list]);
        }

        if ($rest !== '' && preg_match('#^([^/]{1,190})(/nachtrag)?$#', $rest, $m)) {
            $t = TicketService::findForSystem($sid, rawurldecode($m[1]));
            if ($t === null) {
                Http::json(['error' => 'not_found', 'message' => 'Ticket nicht gefunden (nur eigene Tickets sind sichtbar).'], 404);
            }
            if (empty($m[2]) && $method === 'GET') {
                Http::json(TicketService::forApi($t));
            }
            if (!empty($m[2]) && $method === 'POST') {
                $in = self::body();
                try {
                    TicketService::comment((int) $t['id'], is_string($in['body'] ?? null) ? $in['body'] : '', $sid, is_string($in['author'] ?? null) ? $in['author'] : '');
                } catch (TicketException $e) {
                    Http::json(['error' => 'invalid', 'message' => $e->getMessage()], 422);
                }
                Http::json(TicketService::forApi(TicketService::find((int) $t['id'])), 201);
            }
        }
        Http::json(['error' => 'not_found'], 404);
    }

    /** @return array<string, mixed> */
    private static function body(): array
    {
        $raw = (string) file_get_contents('php://input');
        if (strlen($raw) > 256 * 1024) {
            Http::json(['error' => 'too_large', 'message' => 'Höchstens 256 KB.'], 413);
        }
        $in = json_decode($raw, true);
        if (!is_array($in)) {
            Http::json(['error' => 'invalid_json', 'message' => 'Erwartet wird ein JSON-Objekt.'], 400);
        }
        return $in;
    }

    private static function key(): string
    {
        $h = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if ($h === '' && function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $k => $v) {
                if (strtolower((string) $k) === 'authorization') {
                    $h = (string) $v;
                }
            }
        }
        if ($h !== '' && preg_match('/^Bearer\s+(\S+)$/i', trim($h), $m)) {
            return $m[1];
        }
        // Fallback für Hoster, die den Authorization-Header verwerfen
        return trim((string) ($_SERVER['HTTP_X_TICKET_KEY'] ?? ''));
    }
}

<?php
declare(strict_types=1);

/**
 * WEITBLICK Ticket-Client für PHP-Systeme (SafetyHub, ELINA, Website …).
 * Eine Datei, keine Abhängigkeiten außer ext-curl.
 *
 *   $tickets = new WeitblickTickets(
 *       'https://weitblick.at/admincenter/public/index.php?r=', // Adresse des Admincenters (mit pretty_urls: 'https://admin.weitblick.at')
 *       getenv('WEITBLICK_TICKET_KEY')                         // Schlüssel des Systems (Tickets → Systeme), nie ins Repository
 *   );
 *   $t = $tickets->create(['title' => '…', 'description' => '…', 'priority' => 'high', 'external_ref' => 'SH-123']);
 *   $t = $tickets->get('SH-123');               // Status und öffentliche Antworten
 *   $tickets->comment('SH-123', 'Weitere Info', 'Max Muster');
 *   $list = $tickets->changedSince('2026-11-25T08:00:00Z');
 *
 * Fehler werfen eine RuntimeException mit der deutschen Meldung des Admincenters.
 * Mit external_ref darf man bei Netzwerkfehlern einfach wiederholen: es entsteht kein zweites Ticket.
 */
final class WeitblickTickets
{
    public function __construct(
        private string $baseUrl,
        private string $key,
        private int $timeoutSeconds = 10
    ) {
    }

    /** @return array<string, mixed> */
    public function status(): array
    {
        return $this->request('GET', '/api/v1/tickets/status');
    }

    /**
     * @param array<string, mixed> $ticket title, description, type, priority, category, external_ref, reporter{name,email}, product, context{}
     * @return array<string, mixed> enthält number, status, created (false, wenn die external_ref schon bekannt war)
     */
    public function create(array $ticket): array
    {
        return $this->request('POST', '/api/v1/tickets', $ticket);
    }

    /** Ticket über Nummer (T-2026-0007) oder eigene Referenz. @return array<string, mixed> */
    public function get(string $numberOrRef): array
    {
        return $this->request('GET', '/api/v1/tickets/' . rawurlencode($numberOrRef));
    }

    /** @return array<string, mixed> */
    public function comment(string $numberOrRef, string $body, string $author = ''): array
    {
        return $this->request('POST', '/api/v1/tickets/' . rawurlencode($numberOrRef) . '/nachtrag', ['body' => $body, 'author' => $author]);
    }

    /** Eigene Tickets, die sich seit $isoTime geändert haben (auch erledigte). @return list<array<string, mixed>> */
    public function changedSince(string $isoTime, int $limit = 100): array
    {
        return $this->request('GET', '/api/v1/tickets', null, ['status' => 'alle', 'seit' => $isoTime, 'limit' => (string) $limit])['tickets'] ?? [];
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $body = null, array $query = []): array
    {
        $url = rtrim($this->baseUrl, '/') . $path;
        if ($query) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }
        $headers = ['Authorization: Bearer ' . $this->key, 'X-Ticket-Key: ' . $this->key, 'Accept: application/json'];
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_CUSTOMREQUEST => $method,
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new RuntimeException('Admincenter nicht erreichbar: ' . $err);
        }
        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            throw new RuntimeException("Unerwartete Antwort vom Admincenter (HTTP $status).");
        }
        if ($status >= 400) {
            throw new RuntimeException((string) ($data['message'] ?? $data['error'] ?? "HTTP $status"), $status);
        }
        return $data;
    }
}

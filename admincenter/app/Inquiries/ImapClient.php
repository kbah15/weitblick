<?php
declare(strict_types=1);

namespace Admincenter\Inquiries;

/**
 * Schlanker IMAP-Client (RFC 3501) ohne PHP-Erweiterung imap – die fehlt auf vielen Webhostings
 * und ist ab PHP 8.4 nicht mehr enthalten. Kann genau das, was der Anfragen-Abruf braucht.
 */
final class ImapClient
{
    /** @var resource */
    private $stream;
    private int $tag = 0;

    /** @param resource $stream bereits geöffnete Verbindung */
    public function __construct($stream)
    {
        $this->stream = $stream;
    }

    /** @param 'ssl'|'starttls'|'none' $security */
    public static function connect(string $host, int $port, string $security, int $timeout = 15): self
    {
        if (!preg_match('/^[A-Za-z0-9.\-]+$/', $host)) {
            throw new \RuntimeException('Ungültiger Servername.');
        }
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true, 'peer_name' => $host]]);
        $scheme = $security === 'ssl' ? 'ssl' : 'tcp';
        $stream = @stream_socket_client("$scheme://$host:$port", $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if ($stream === false) {
            throw new \RuntimeException("Verbindung zu $host:$port nicht möglich ($errstr).");
        }
        stream_set_timeout($stream, $timeout);
        $client = new self($stream);
        $client->greeting();
        if ($security === 'starttls') {
            $client->command('STARTTLS');
            if (!@stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                throw new \RuntimeException('STARTTLS fehlgeschlagen.');
            }
        }
        return $client;
    }

    public function greeting(): void
    {
        $line = $this->readLine();
        if (!str_starts_with($line, '* OK') && !str_starts_with($line, '* PREAUTH')) {
            throw new \RuntimeException('Unerwartete Begrüßung des Mailservers.');
        }
    }

    public function login(string $user, string $pass): void
    {
        try {
            $this->command('LOGIN ' . self::quote($user) . ' ' . self::quote($pass));
        } catch (\RuntimeException) {
            throw new \RuntimeException('Anmeldung am Postfach fehlgeschlagen. Benutzername oder Passwort prüfen.');
        }
    }

    public function select(string $folder): void
    {
        $this->command('SELECT ' . self::quote($folder));
    }

    /** @return list<int> UIDs der ungelesenen Nachrichten */
    public function unseen(): array
    {
        $uids = [];
        foreach ($this->command('UID SEARCH UNSEEN') as $line) {
            if (preg_match('/^\* SEARCH\b(.*)$/i', $line, $m)) {
                foreach (preg_split('/\s+/', trim($m[1])) ?: [] as $n) {
                    if (ctype_digit($n)) {
                        $uids[] = (int) $n;
                    }
                }
            }
        }
        sort($uids);
        return $uids;
    }

    /** Ganze Nachricht, ohne sie als gelesen zu markieren. */
    public function fetch(int $uid): string
    {
        foreach ($this->command("UID FETCH $uid BODY.PEEK[]", true) as $item) {
            if (is_array($item)) {
                return $item['literal'];
            }
        }
        return '';
    }

    public function markSeen(int $uid): void
    {
        $this->command("UID STORE $uid +FLAGS.SILENT (\\Seen)");
    }

    public function logout(): void
    {
        try {
            $this->command('LOGOUT');
        } catch (\Throwable) {
            // egal – Verbindung wird ohnehin geschlossen
        }
        @fclose($this->stream);
    }

    /**
     * Befehl senden und Antwort bis zur getaggten Statuszeile lesen.
     * @return list<string|array{line: string, literal: string}>
     */
    private function command(string $cmd, bool $literals = false): array
    {
        $tag = sprintf('A%03d', ++$this->tag);
        $this->write("$tag $cmd\r\n");
        $out = [];
        while (true) {
            $line = $this->readLine();
            if (str_starts_with($line, "$tag ")) {
                $status = strtoupper(substr($line, strlen($tag) + 1, 2));
                if ($status !== 'OK') {
                    throw new \RuntimeException('Mailserver: ' . substr($line, strlen($tag) + 1));
                }
                return $out;
            }
            if (preg_match('/\{(\d+)\}$/', $line, $m)) {
                $literal = $this->readBytes((int) $m[1]);
                $rest = $this->readLine(); // Rest der Antwortzeile, meist ")"
                $out[] = $literals ? ['line' => $line, 'literal' => $literal] : $line . ' ' . $rest;
                continue;
            }
            $out[] = $line;
        }
    }

    private function write(string $data): void
    {
        if (@fwrite($this->stream, $data) === false) {
            throw new \RuntimeException('Verbindung zum Mailserver unterbrochen.');
        }
    }

    private function readLine(): string
    {
        $line = fgets($this->stream);
        if ($line === false) {
            $meta = stream_get_meta_data($this->stream);
            throw new \RuntimeException(!empty($meta['timed_out']) ? 'Mailserver antwortet nicht (Zeitüberschreitung).' : 'Verbindung zum Mailserver unterbrochen.');
        }
        return rtrim($line, "\r\n");
    }

    private function readBytes(int $n): string
    {
        if ($n > 30 * 1024 * 1024) {
            throw new \RuntimeException('Nachricht zu groß.');
        }
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = fread($this->stream, min(8192, $n - strlen($buf)));
            if ($chunk === false || $chunk === '') {
                throw new \RuntimeException('Verbindung zum Mailserver unterbrochen.');
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    private static function quote(string $s): string
    {
        if (preg_match('/[\r\n\x00]/', $s)) {
            throw new \RuntimeException('Ungültige Zeichen in den Zugangsdaten.');
        }
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"';
    }
}

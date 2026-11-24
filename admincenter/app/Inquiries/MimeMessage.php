<?php
declare(strict_types=1);

namespace Admincenter\Inquiries;

/**
 * Liest eine Roh-E-Mail (RFC 5322 / MIME) so weit, wie es für Anfragen nötig ist:
 * Absender, Betreff, Message-ID und der lesbare Text. Anhänge werden übergangen.
 */
final class MimeMessage
{
    public string $fromEmail = '';
    public string $fromName = '';
    public string $subject = '';
    public string $messageId = '';
    public string $inReplyTo = '';
    public string $date = '';
    public string $text = '';
    /** Abwesenheitsnotiz, Newsletter o. Ä. – darauf keine automatische Antwort senden */
    public bool $automatic = false;
    /** Unzustellbarkeitsmeldung – wird gar nicht als Anfrage übernommen */
    public bool $bounce = false;
    /** Vom Admincenter selbst verschickt (Benachrichtigung, Bestätigung) – nie als Anfrage übernehmen */
    public bool $ownMail = false;

    private const MAX_TEXT = 60000;

    public static function parse(string $raw): self
    {
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        [$headers, $body] = self::splitHeaders($raw);
        $m = new self();

        [$m->fromName, $m->fromEmail] = self::address(self::decodeHeader($headers['from'] ?? ''));
        if (isset($headers['reply-to'])) {
            [$rName, $rEmail] = self::address(self::decodeHeader($headers['reply-to']));
            if ($rEmail !== '') {
                $m->fromEmail = $rEmail;
                $m->fromName = $rName !== '' ? $rName : $m->fromName;
            }
        }
        $m->subject = self::oneLine(self::decodeHeader($headers['subject'] ?? ''));
        $m->messageId = self::msgId($headers['message-id'] ?? '');
        $m->inReplyTo = self::msgId($headers['in-reply-to'] ?? '');
        $ts = isset($headers['date']) ? strtotime($headers['date']) : false;
        $m->date = $ts ? gmdate('Y-m-d H:i:s', $ts) : '';

        $auto = strtolower(trim($headers['auto-submitted'] ?? 'no'));
        $prec = strtolower(trim($headers['precedence'] ?? ''));
        $m->automatic = ($auto !== '' && $auto !== 'no') || in_array($prec, ['bulk', 'junk', 'list', 'auto_reply'], true)
            || isset($headers['x-autoreply']) || isset($headers['x-autorespond']) || isset($headers['list-id']);
        $local = strtolower(strstr($m->fromEmail, '@', true) ?: '');
        $m->bounce = in_array($local, ['mailer-daemon', 'postmaster'], true);
        if ($m->bounce || preg_match('/^(no-?reply|do-?not-?reply)$/', $local)) {
            $m->automatic = true;
        }

        $m->ownMail = isset($headers['x-weitblick-admincenter']);

        $found = ['plain' => null, 'html' => null];
        self::walk($headers, $body, $found, 0);
        if ($found['plain'] !== null && trim($found['plain']) !== '') {
            $text = $found['plain'];
        } elseif ($found['html'] !== null) {
            $text = self::htmlToText($found['html']);
        } else {
            $text = '';
        }
        $text = mb_scrub($text, 'UTF-8');
        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
        $text = trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);
        $m->text = mb_substr($text, 0, self::MAX_TEXT);
        return $m;
    }

    /** @return array{0: array<string, string>, 1: string} */
    private static function splitHeaders(string $raw): array
    {
        $pos = strpos($raw, "\n\n");
        $head = $pos === false ? $raw : substr($raw, 0, $pos);
        $body = $pos === false ? '' : substr($raw, $pos + 2);
        $head = preg_replace("/\n[ \t]+/", ' ', $head) ?? $head;
        $headers = [];
        foreach (explode("\n", $head) as $line) {
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $colon)));
            if (!isset($headers[$name])) {
                $headers[$name] = trim(substr($line, $colon + 1));
            }
        }
        return [$headers, $body];
    }

    /** @param array<string, ?string> $found */
    private static function walk(array $headers, string $body, array &$found, int $depth): void
    {
        if ($depth > 8) {
            return;
        }
        [$type, $params] = self::contentType($headers['content-type'] ?? 'text/plain');
        $disposition = strtolower($headers['content-disposition'] ?? '');
        if (str_starts_with($type, 'multipart/')) {
            $boundary = $params['boundary'] ?? '';
            if ($boundary === '') {
                return;
            }
            $chunks = explode("\n--" . $boundary, "\n" . $body);
            array_shift($chunks); // Text vor der ersten Grenze
            foreach ($chunks as $chunk) {
                if (str_starts_with($chunk, '--')) {
                    break; // Ende des Multiparts
                }
                $chunk = (string) preg_replace('/^[ \t]*\n/', '', $chunk, 1);
                [$h, $b] = self::splitHeaders($chunk);
                self::walk($h, $b, $found, $depth + 1);
            }
            return;
        }
        if (str_starts_with($disposition, 'attachment')) {
            return;
        }
        if ($type !== 'text/plain' && $type !== 'text/html') {
            return;
        }
        $key = $type === 'text/plain' ? 'plain' : 'html';
        if ($found[$key] !== null) {
            return;
        }
        $decoded = self::decodeBody($body, strtolower(trim($headers['content-transfer-encoding'] ?? '')));
        $found[$key] = str_replace(["\r\n", "\r"], "\n", self::toUtf8($decoded, $params['charset'] ?? 'utf-8'));
    }

    /** @return array{0: string, 1: array<string, string>} */
    private static function contentType(string $value): array
    {
        $parts = explode(';', $value);
        $type = strtolower(trim((string) array_shift($parts)));
        $params = [];
        if (preg_match_all('/([a-z0-9*_-]+)\s*=\s*("([^"]*)"|[^;\s]+)/i', $value, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $p) {
                $params[strtolower($p[1])] = isset($p[3]) && $p[3] !== '' ? $p[3] : trim($p[2], '"');
            }
        }
        return [$type, $params];
    }

    private static function decodeBody(string $body, string $encoding): string
    {
        return match ($encoding) {
            'base64' => (string) base64_decode((string) preg_replace('/[^A-Za-z0-9+\/=]/', '', $body)),
            'quoted-printable' => quoted_printable_decode(str_replace("\n", "\r\n", $body)),
            default => $body,
        };
    }

    private static function toUtf8(string $s, string $charset): string
    {
        $charset = strtolower(trim($charset));
        if ($charset === '' || $charset === 'utf-8' || $charset === 'utf8' || $charset === 'us-ascii') {
            return $s;
        }
        try {
            return mb_convert_encoding($s, 'UTF-8', $charset);
        } catch (\ValueError) {
            $c = @iconv($charset, 'UTF-8//IGNORE', $s);
            return $c === false ? $s : $c;
        }
    }

    public static function decodeHeader(string $value): string
    {
        if (!str_contains($value, '=?')) {
            return mb_scrub($value, 'UTF-8');
        }
        // Leerraum zwischen zwei kodierten Wörtern gehört nicht zum Text (RFC 2047)
        $value = preg_replace('/(\?=)\s+(=\?)/', '$1$2', $value) ?? $value;
        $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
        if ($decoded === false) {
            $decoded = mb_decode_mimeheader($value);
        }
        return mb_scrub($decoded, 'UTF-8');
    }

    /** @return array{0: string, 1: string} Name, E-Mail */
    private static function address(string $value): array
    {
        if (preg_match('/^(.*)<([^>]+)>/s', $value, $m)) {
            $name = trim($m[1], " \t\"'");
            $email = trim($m[2]);
        } else {
            $name = '';
            $email = trim($value);
            if (preg_match('/^(\S+@\S+)\s*\((.*)\)$/', $email, $mm)) {
                [$email, $name] = [$mm[1], $mm[2]];
            }
        }
        $email = mb_strtolower($email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $email = '';
        }
        return [self::oneLine($name), $email];
    }

    private static function msgId(string $value): string
    {
        if (preg_match('/<([^<>\s]+)>/', $value, $m)) {
            return mb_substr($m[1], 0, 250);
        }
        return mb_substr(trim($value), 0, 250);
    }

    private static function oneLine(string $s): string
    {
        return trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '');
    }

    public static function htmlToText(string $html): string
    {
        $html = preg_replace('#<(style|script|head)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
        $html = preg_replace('#<br\s*/?>#i', "\n", $html) ?? $html;
        $html = preg_replace('#</(p|div|tr|li|h[1-6]|table|blockquote)>#i', "\n\n", $html) ?? $html;
        $html = preg_replace('#<li\b[^>]*>#i', '- ', $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\u{00A0}", ' ', $text);
        $text = preg_replace("/[ \t]+/", ' ', $text) ?? $text;
        $text = preg_replace("/ *\n */", "\n", $text) ?? $text;
        return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);
    }
}

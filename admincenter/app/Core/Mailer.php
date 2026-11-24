<?php
declare(strict_types=1);

namespace Admincenter\Core;

use Admincenter\Mail\MailDesign;

/**
 * Versand über PHP mail() (bei World4You verfügbar), als HTML mit Textfassung.
 * mail.driver = 'log' schreibt nur Empfänger und Betreff in storage/logs/mail.log (ohne Inhalt),
 * 'memory' hält die Mails für Tests fest.
 */
final class Mailer
{
    /** @var list<array{to: string, subject: string, body: string, html: ?string, headers: array<string, string>, attachments: list<array{name: string, type: string, data: string}>}> */
    public static array $sent = [];

    /** @param list<array{name: string, type: string, data: string}> $attachments */
    public static function send(string $to, string $subject, string $text, ?string $html = null, ?string $replyTo = null, array $attachments = []): bool
    {
        $to = trim($to);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $subject = trim(preg_replace('/[\r\n]+/', ' ', $subject) ?? '');
        $fromEmail = MailDesign::get('mail.from_email');
        $fromName = MailDesign::get('mail.from_name');
        if ($replyTo === null || !filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
            $replyTo = MailDesign::get('mail.reply_to') ?: $fromEmail;
        }
        $headers = [
            'From' => sprintf('=?UTF-8?B?%s?= <%s>', base64_encode($fromName), $fromEmail),
            'Reply-To' => $replyTo,
            'MIME-Version' => '1.0',
            // Kennzeichen, damit der Anfragen-Abruf eigene Mails nicht als neue Anfrage übernimmt
            'X-Weitblick-Admincenter' => AC_VERSION,
        ];

        if ($html === null && !$attachments) {
            $headers['Content-Type'] = 'text/plain; charset=UTF-8';
            $headers['Content-Transfer-Encoding'] = '8bit';
            $body = $text;
        } else {
            [$type, $body] = self::alternative($text, $html);
            if ($attachments) {
                $mixed = 'wbm_' . bin2hex(random_bytes(12));
                $parts = "--$mixed\r\nContent-Type: $type\r\n\r\n$body";
                foreach ($attachments as $a) {
                    $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $a['name']) ?: 'anhang';
                    $mime = preg_match('#^[a-z]+/[a-z0-9.+-]+$#i', $a['type']) ? $a['type'] : 'application/octet-stream';
                    $parts .= "--$mixed\r\nContent-Type: $mime; name=\"$name\"\r\nContent-Disposition: attachment; filename=\"$name\"\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                        . chunk_split(base64_encode($a['data']));
                }
                $type = 'multipart/mixed; boundary="' . $mixed . '"';
                $body = $parts . "--$mixed--\r\n";
            }
            $headers['Content-Type'] = $type;
        }

        $driver = (string) Config::get('mail.driver', 'mail');
        if ($driver === 'memory') {
            self::$sent[] = ['to' => $to, 'subject' => $subject, 'body' => $text, 'html' => $html, 'headers' => $headers, 'attachments' => $attachments];
            return true;
        }
        if ($driver === 'log') {
            $line = sprintf("[%s] an %s: %s\n", gmdate('c'), $to, $subject);
            return file_put_contents(AC_ROOT . '/storage/logs/mail.log', $line, FILE_APPEND) !== false;
        }
        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $params = filter_var($fromEmail, FILTER_VALIDATE_EMAIL) ? '-f' . $fromEmail : '';
        return mail($to, $encodedSubject, $body, $headers, $params);
    }

    /**
     * Vorlage rendern und senden.
     * @param array<string, string> $vars
     * @param list<array{name: string, type: string, data: string}> $attachments
     */
    public static function sendTemplate(string $to, string $templateKey, array $vars, ?string $replyTo = null, array $attachments = []): bool
    {
        $mail = \Admincenter\Mail\MailTemplates::render($templateKey, $vars);
        return self::send($to, $mail['subject'], $mail['text'], $mail['html'], $replyTo, $attachments);
    }

    /** @return array{0: string, 1: string} Content-Type und Inhalt (Text, optional mit HTML) */
    private static function alternative(string $text, ?string $html): array
    {
        if ($html === null) {
            // nur innerhalb von multipart/mixed verwendet: Kodierungs-Header hängt am Typ
            return ["text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64", chunk_split(base64_encode($text))];
        }
        $boundary = 'wb_' . bin2hex(random_bytes(12));
        $body = "--$boundary\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text))
            . "--$boundary\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($html))
            . "--$boundary--\r\n";
        return ['multipart/alternative; boundary="' . $boundary . '"', $body];
    }
}

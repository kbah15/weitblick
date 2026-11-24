<?php
declare(strict_types=1);

namespace Admincenter\Core;

/**
 * Versand über PHP mail() (bei World4You verfügbar).
 * In Tests oder mit mail.driver = 'log' wird nur in storage/logs/mail.log geschrieben – ohne Schlüssel.
 */
final class Mailer
{
    /** @var list<array{to: string, subject: string, body: string}> */
    public static array $sent = [];

    public static function send(string $to, string $subject, string $body): bool
    {
        $driver = (string) Config::get('mail.driver', 'mail');
        if ($driver === 'memory') {
            self::$sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
            return true;
        }
        if ($driver === 'log') {
            $line = sprintf("[%s] an %s: %s\n", gmdate('c'), $to, $subject);
            return file_put_contents(AC_ROOT . '/storage/logs/mail.log', $line, FILE_APPEND) !== false;
        }
        $from = (string) Config::get('mail.from', 'lizenz@weitblick.at');
        $fromName = (string) Config::get('mail.from_name', 'WEITBLICK');
        $headers = [
            'From' => sprintf('=?UTF-8?B?%s?= <%s>', base64_encode($fromName), $from),
            'Reply-To' => $from,
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => '8bit',
        ];
        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        return mail($to, $encodedSubject, $body, $headers, '-f' . $from);
    }
}

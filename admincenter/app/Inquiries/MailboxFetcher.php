<?php
declare(strict_types=1);

namespace Admincenter\Inquiries;

use Admincenter\Core\Audit;
use Admincenter\Core\Db;
use Admincenter\Core\Secret;
use Admincenter\Core\Settings;

/**
 * Holt ungelesene Mails aus dem Anfragen-Postfach (IMAP) und macht daraus Anfragen.
 * Antworten auf eine bestehende Anfrage (Betreff mit [A-2026-0007]) werden dort angehängt.
 * Verarbeitete Mails werden im Postfach als gelesen markiert, nicht gelöscht.
 */
final class MailboxFetcher
{
    public const INTERVAL_MINUTES = 5;
    private const MAX_PER_RUN = 25;

    /** @var (callable(): ImapClient)|null nur für Tests */
    public static $connector = null;

    public static function configured(): bool
    {
        return Settings::get('inquiry.imap_enabled') === '1'
            && Settings::get('inquiry.imap_host') !== ''
            && Settings::get('inquiry.imap_user') !== '';
    }

    /** Abruf, wenn der letzte länger als INTERVAL_MINUTES her ist (für Seitenaufrufe und Cronjob). */
    public static function runIfDue(): ?array
    {
        if (!self::configured()) {
            return null;
        }
        $last = (int) Settings::get('inquiry.last_fetch', '0');
        if (time() - $last < self::INTERVAL_MINUTES * 60) {
            return null;
        }
        return self::run();
    }

    /** @return array{new: int, appended: int, skipped: int, error: string} */
    public static function run(): array
    {
        $result = ['new' => 0, 'appended' => 0, 'skipped' => 0, 'error' => ''];
        if (!self::configured()) {
            $result['error'] = 'Das Postfach ist noch nicht eingerichtet.';
            return $result;
        }
        // Zeitstempel sofort setzen, damit parallele Seitenaufrufe nicht gleichzeitig abrufen
        Settings::set('inquiry.last_fetch', (string) time());
        $client = null;
        try {
            $client = self::$connector !== null ? (self::$connector)() : self::connect();
            $client->login(Settings::get('inquiry.imap_user'), Secret::decrypt(Settings::get('inquiry.imap_pass')));
            $client->select(Settings::get('inquiry.imap_folder', 'INBOX'));
            foreach (array_slice($client->unseen(), 0, self::MAX_PER_RUN) as $uid) {
                $raw = $client->fetch($uid);
                $outcome = self::import($raw);
                $result[$outcome]++;
                $client->markSeen($uid);
            }
        } catch (\Throwable $e) {
            $result['error'] = $e->getMessage();
            error_log('Anfragen-Abruf: ' . $e->getMessage());
        } finally {
            $client?->logout();
        }
        Settings::set('inquiry.last_fetch_result', json_encode($result + ['at' => Db::now()], JSON_UNESCAPED_UNICODE) ?: '');
        if ($result['new'] || $result['appended'] || $result['error'] !== '') {
            Audit::log('anfragen_abruf', null, null, sprintf('%d neu, %d zugeordnet%s', $result['new'], $result['appended'], $result['error'] !== '' ? ' · Fehler: ' . $result['error'] : ''));
        }
        return $result;
    }

    /** Eine Roh-Mail übernehmen. @return 'new'|'appended'|'skipped' */
    public static function import(string $raw): string
    {
        $mail = MimeMessage::parse($raw);
        if ($mail->bounce || $mail->ownMail) {
            return 'skipped';
        }
        $messageId = $mail->messageId !== '' ? $mail->messageId : 'sha1-' . sha1($raw);
        if (InquiryService::knownMessage($messageId)) {
            return 'skipped';
        }
        $text = $mail->text !== '' ? $mail->text : '(kein lesbarer Text – bitte im Postfach ansehen)';
        $existing = InquiryService::findByTag($mail->subject);
        if ($existing !== null) {
            InquiryService::appendMail($existing, $text, $messageId);
            return 'appended';
        }
        try {
            InquiryService::create([
                'name' => $mail->fromName,
                'email' => $mail->fromEmail,
                'subject' => $mail->subject,
                'message' => $text,
            ], 'email', [
                'message_id' => $messageId,
                'received_at' => $mail->date,
                'automatic' => $mail->automatic,
            ]);
        } catch (InquiryException) {
            return 'skipped'; // z. B. weder Absender noch Text
        }
        return 'new';
    }

    private static function connect(): ImapClient
    {
        $security = Settings::get('inquiry.imap_security', 'ssl');
        $port = (int) Settings::get('inquiry.imap_port', $security === 'ssl' ? '993' : '143');
        return ImapClient::connect(Settings::get('inquiry.imap_host'), $port, $security);
    }

    /** Verbindung prüfen, ohne etwas abzurufen. Gibt die Anzahl ungelesener Mails zurück. */
    public static function test(): int
    {
        $client = self::$connector !== null ? (self::$connector)() : self::connect();
        try {
            $client->login(Settings::get('inquiry.imap_user'), Secret::decrypt(Settings::get('inquiry.imap_pass')));
            $client->select(Settings::get('inquiry.imap_folder', 'INBOX'));
            return count($client->unseen());
        } finally {
            $client->logout();
        }
    }
}

<?php
declare(strict_types=1);

namespace Admincenter\Inquiries;

use Admincenter\Core\Audit;
use Admincenter\Core\Db;
use Admincenter\Core\Http;
use Admincenter\Core\Mailer;
use Admincenter\Core\Settings;

/** Anfragen: Eingang, Bearbeitung, Antwort. Quelle ist das Website-Formular, das Postfach oder die manuelle Erfassung. */
final class InquiryService
{
    public const STATUS = [
        'new' => 'Neu',
        'open' => 'In Bearbeitung',
        'waiting' => 'Wartet auf Kunden',
        'done' => 'Erledigt',
        'spam' => 'Spam',
    ];

    public const SOURCES = ['web' => 'Website', 'email' => 'E-Mail', 'manual' => 'Manuell'];

    public const EVENTS = [
        'note' => 'Notiz',
        'reply' => 'Antwort gesendet',
        'mail_in' => 'Weitere Nachricht',
        'status' => 'Status',
        'assign' => 'Zuständig',
    ];

    /**
     * Neue Anfrage anlegen.
     * @param array<string, mixed> $in name, company, email, phone, subject, message, product, page
     * @param array{message_id?: string, received_at?: string, automatic?: bool, user_id?: ?int} $opt
     */
    public static function create(array $in, string $source, array $opt = []): int
    {
        if (!isset(self::SOURCES[$source])) {
            throw new InquiryException('Unbekannte Quelle.');
        }
        $str = static fn (string $k, int $max): string => mb_substr(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', is_scalar($in[$k] ?? null) ? (string) $in[$k] : '') ?? ''), 0, $max);
        $line = static fn (string $k, int $max): string => trim(preg_replace('/\s+/u', ' ', $str($k, $max)) ?? '');

        $message = str_replace(["\r\n", "\r"], "\n", $str('message', 60000));
        $email = mb_strtolower($line('email', 190));
        $name = $line('name', 190);
        $subject = $line('subject', 255);

        if (trim($message) === '') {
            throw new InquiryException('Bitte eine Nachricht eingeben.');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InquiryException('Die E-Mail-Adresse ist ungültig.');
        }
        if ($source === 'web' && $email === '') {
            throw new InquiryException('Bitte eine E-Mail-Adresse angeben.');
        }
        if ($name === '' && $email === '' && $source !== 'manual') {
            throw new InquiryException('Bitte Name oder E-Mail-Adresse angeben.');
        }
        if ($subject === '') {
            $first = trim((string) strtok($message, "\n"));
            $subject = mb_strlen($first) > 80 ? mb_substr($first, 0, 77) . '…' : $first;
        }

        $productId = null;
        $product = $line('product', 60);
        if ($product !== '') {
            $productId = ctype_digit($product)
                ? Db::value('SELECT id FROM products WHERE id = ?', [(int) $product])
                : Db::value('SELECT id FROM products WHERE code = ?', [strtoupper($product)]);
            $productId = $productId === null || $productId === false ? null : (int) $productId;
        }
        $customerId = null;
        if ($email !== '') {
            $c = Db::value('SELECT id FROM customers WHERE email = ? ORDER BY id LIMIT 1', [$email]);
            $customerId = $c === null || $c === false ? null : (int) $c;
        }

        $now = Db::now();
        $id = Db::insert('inquiries', [
            'source' => $source,
            'status' => 'new',
            'name' => $name,
            'company' => $line('company', 190) ?: null,
            'email' => $email ?: null,
            'phone' => $line('phone', 60) ?: null,
            'subject' => $subject,
            'message' => $message,
            'product_id' => $productId,
            'customer_id' => $customerId,
            'page' => $line('page', 255) ?: null,
            'message_id' => ($opt['message_id'] ?? '') ?: null,
            'received_at' => ($opt['received_at'] ?? '') ?: $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $number = self::numberFor($id);
        Db::run('UPDATE inquiries SET number = ? WHERE id = ?', [$number, $id]);
        Audit::log('anfrage_eingegangen', 'inquiry', $id, $number . ' · ' . self::SOURCES[$source]);

        $inq = self::find($id);
        self::notifyTeam($inq);
        if ($source !== 'manual' && $email !== '' && empty($opt['automatic']) && Settings::get('inquiry.confirm', '1') === '1') {
            Mailer::sendTemplate($email, 'inquiry_confirmation', self::vars($inq), self::replyAddress());
        }
        return $id;
    }

    public static function numberFor(int $id): string
    {
        return sprintf('A-%s-%04d', date('Y'), $id);
    }

    /** @return array<string, mixed> */
    public static function find(int $id): array
    {
        $row = Db::one(
            'SELECT i.*, p.name AS product_name, c.name AS customer_name, u.name AS assigned_name
             FROM inquiries i
             LEFT JOIN products p ON p.id = i.product_id
             LEFT JOIN customers c ON c.id = i.customer_id
             LEFT JOIN users u ON u.id = i.assigned_to
             WHERE i.id = ?',
            [$id]
        );
        if ($row === null) {
            throw new InquiryException('Anfrage nicht gefunden.');
        }
        return $row;
    }

    /** Anfragenummer aus einem Betreff wie "Re: Ihre Anfrage [A-2026-0007]". */
    public static function findByTag(string $subject): ?int
    {
        if (!preg_match('/\[(A-\d{4}-\d{4,})\]/', $subject, $m)) {
            return null;
        }
        $id = Db::value('SELECT id FROM inquiries WHERE number = ?', [$m[1]]);
        return $id === null || $id === false ? null : (int) $id;
    }

    public static function knownMessage(string $messageId): bool
    {
        if ($messageId === '') {
            return false;
        }
        return (bool) Db::value('SELECT 1 FROM inquiries WHERE message_id = ?', [$messageId])
            || (bool) Db::value('SELECT 1 FROM inquiry_events WHERE message_id = ?', [$messageId]);
    }

    /** Weitere Nachricht des Absenders zu einer bestehenden Anfrage: holt sie wieder nach oben. */
    public static function appendMail(int $id, string $text, string $messageId): void
    {
        self::event($id, 'mail_in', $text, null, $messageId ?: null);
        Db::run("UPDATE inquiries SET status = 'new', updated_at = ? WHERE id = ? AND status <> 'spam'", [Db::now(), $id]);
        Audit::log('anfrage_nachricht', 'inquiry', $id);
    }

    public static function setStatus(int $id, string $status, ?int $userId): void
    {
        if (!isset(self::STATUS[$status])) {
            throw new InquiryException('Unbekannter Status.');
        }
        $old = (string) self::find($id)['status'];
        if ($old === $status) {
            return;
        }
        Db::run('UPDATE inquiries SET status = ?, updated_at = ? WHERE id = ?', [$status, Db::now(), $id]);
        self::event($id, 'status', self::STATUS[$old] . ' → ' . self::STATUS[$status], $userId);
        Audit::log('anfrage_status', 'inquiry', $id, $status);
    }

    public static function assign(int $id, ?int $assignee, ?int $userId): void
    {
        $inq = self::find($id);
        if ($assignee !== null && Db::value('SELECT id FROM users WHERE id = ? AND active = 1', [$assignee]) === null) {
            throw new InquiryException('Unbekannter Benutzer.');
        }
        Db::run('UPDATE inquiries SET assigned_to = ?, updated_at = ? WHERE id = ?', [$assignee, Db::now(), $id]);
        $name = $assignee === null ? 'niemand' : (string) Db::value('SELECT name FROM users WHERE id = ?', [$assignee]);
        self::event($id, 'assign', $name, $userId);
        if ($inq['status'] === 'new' && $assignee !== null) {
            Db::run("UPDATE inquiries SET status = 'open' WHERE id = ?", [$id]);
        }
    }

    public static function note(int $id, string $text, ?int $userId): void
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if ($text === '') {
            throw new InquiryException('Die Notiz ist leer.');
        }
        self::find($id);
        self::event($id, 'note', mb_substr($text, 0, 20000), $userId);
    }

    /** Antwort an den Absender senden (gestaltet über die Vorlage „Antwort auf Anfrage“). */
    public static function reply(int $id, string $text, ?int $userId): void
    {
        $inq = self::find($id);
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if ($text === '') {
            throw new InquiryException('Die Antwort ist leer.');
        }
        if (empty($inq['email'])) {
            throw new InquiryException('Diese Anfrage hat keine E-Mail-Adresse.');
        }
        $ok = Mailer::sendTemplate((string) $inq['email'], 'inquiry_reply', self::vars($inq) + ['antwort' => $text], self::replyAddress());
        if (!$ok) {
            throw new InquiryException('Die Antwort konnte nicht gesendet werden.');
        }
        $now = Db::now();
        self::event($id, 'reply', mb_substr($text, 0, 20000), $userId);
        $status = in_array($inq['status'], ['new', 'open'], true) ? 'waiting' : (string) $inq['status'];
        Db::run('UPDATE inquiries SET answered_at = ?, status = ?, updated_at = ? WHERE id = ?', [$now, $status, $now, $id]);
        Audit::log('anfrage_beantwortet', 'inquiry', $id, (string) $inq['number']);
    }

    public static function linkCustomer(int $id, ?int $customerId, ?int $userId): void
    {
        self::find($id);
        if ($customerId !== null && Db::value('SELECT id FROM customers WHERE id = ?', [$customerId]) === null) {
            throw new InquiryException('Kunde nicht gefunden.');
        }
        Db::run('UPDATE inquiries SET customer_id = ?, updated_at = ? WHERE id = ?', [$customerId, Db::now(), $id]);
        Audit::log('anfrage_kunde', 'inquiry', $id, (string) $customerId);
    }

    /** Neuen Kunden aus den Angaben der Anfrage anlegen und verknüpfen. */
    public static function createCustomer(int $id, ?int $userId): int
    {
        $inq = self::find($id);
        $company = trim((string) $inq['company']);
        $name = $company !== '' ? $company : trim((string) $inq['name']);
        if ($name === '') {
            $name = (string) $inq['email'];
        }
        if ($name === '') {
            throw new InquiryException('Für einen Kunden fehlt ein Name.');
        }
        $now = Db::now();
        $cid = Db::insert('customers', [
            'name' => $name,
            'contact_person' => $company !== '' && $inq['name'] !== '' ? $inq['name'] : null,
            'email' => $inq['email'],
            'phone' => $inq['phone'],
            'notes' => 'Angelegt aus Anfrage ' . $inq['number'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        Audit::log('kunde_angelegt', 'customer', $cid, $name . ' (aus ' . $inq['number'] . ')');
        self::linkCustomer($id, $cid, $userId);
        return $cid;
    }

    /** @return list<array<string, mixed>> */
    public static function events(int $id): array
    {
        return Db::all(
            'SELECT e.*, u.name AS user_name FROM inquiry_events e LEFT JOIN users u ON u.id = e.user_id WHERE e.inquiry_id = ? ORDER BY e.id',
            [$id]
        );
    }

    /** Empfänger der Benachrichtigung: Einstellung oder alle aktiven Administratoren. @return list<string> */
    public static function notifyAddresses(): array
    {
        $set = Settings::get('inquiry.notify_email');
        if ($set !== '') {
            $list = preg_split('/[\s,;]+/', mb_strtolower($set)) ?: [];
        } else {
            $list = array_map('strval', array_column(Db::all("SELECT email FROM users WHERE active = 1 AND role = 'admin'"), 'email'));
        }
        return array_values(array_unique(array_filter($list, static fn ($e) => (bool) filter_var($e, FILTER_VALIDATE_EMAIL))));
    }

    /** Antworten der Kunden sollen im Anfragen-Postfach landen, damit sie zugeordnet werden. */
    public static function replyAddress(): ?string
    {
        $box = Settings::get('inquiry.imap_user');
        return Settings::get('inquiry.imap_enabled') === '1' && filter_var($box, FILTER_VALIDATE_EMAIL) ? $box : null;
    }

    /** @param array<string, mixed> $inq @return array<string, string> */
    public static function vars(array $inq): array
    {
        return [
            'nummer' => (string) $inq['number'],
            'name' => (string) ($inq['name'] ?: $inq['email']),
            'unternehmen' => (string) ($inq['company'] ?? ''),
            'email' => (string) ($inq['email'] ?? ''),
            'telefon' => (string) ($inq['phone'] ?? ''),
            'betreff' => (string) $inq['subject'],
            'nachricht' => (string) $inq['message'],
            'produkt' => (string) ($inq['product_name'] ?? ''),
            'quelle' => self::SOURCES[(string) $inq['source']] ?? (string) $inq['source'],
            'link' => Http::absoluteUrl('/anfragen/' . $inq['id']),
        ];
    }

    /** @param array<string, mixed> $inq */
    private static function notifyTeam(array $inq): void
    {
        foreach (self::notifyAddresses() as $to) {
            Mailer::sendTemplate($to, 'inquiry_notify', self::vars($inq), filter_var((string) $inq['email'], FILTER_VALIDATE_EMAIL) ? (string) $inq['email'] : null);
        }
    }

    private static function event(int $id, string $type, string $body, ?int $userId, ?string $messageId = null): void
    {
        Db::insert('inquiry_events', [
            'inquiry_id' => $id,
            'user_id' => $userId,
            'type' => $type,
            'body' => $body,
            'message_id' => $messageId,
            'created_at' => Db::now(),
        ]);
    }
}

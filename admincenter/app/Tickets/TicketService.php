<?php
declare(strict_types=1);

namespace Admincenter\Tickets;

use Admincenter\Core\Audit;
use Admincenter\Core\Db;
use Admincenter\Core\Http;
use Admincenter\Core\Mailer;
use Admincenter\Core\Settings;

/**
 * Tickets: zentrale Anlaufstelle für Meldungen aus allen Systemen (ELINA, JARVIS, SafetyHub, Website …).
 * Jedes System meldet über die Schnittstelle mit seinem eigenen Schlüssel; Tickets können auch von Hand erfasst werden.
 */
final class TicketService
{
    public const STATUS = [
        'new' => 'Neu',
        'open' => 'In Bearbeitung',
        'waiting' => 'Wartet auf Rückmeldung',
        'resolved' => 'Gelöst',
        'closed' => 'Geschlossen',
    ];

    /** Diese Status zählen als „offen“. */
    public const OPEN = ['new', 'open', 'waiting'];

    public const PRIORITY = [
        'urgent' => 'Dringend',
        'high' => 'Hoch',
        'normal' => 'Normal',
        'low' => 'Niedrig',
    ];

    public const TYPES = [
        'incident' => 'Störung',
        'bug' => 'Fehler',
        'question' => 'Frage',
        'request' => 'Wunsch',
        'other' => 'Sonstiges',
    ];

    public const EVENTS = [
        'note' => 'Interne Notiz',
        'reply' => 'Antwort',
        'comment' => 'Nachtrag',
        'status' => 'Status',
        'priority' => 'Priorität',
        'assign' => 'Zuständig',
    ];

    /** Andere Schreibweisen, die Systeme schicken dürfen. */
    private const PRIORITY_ALIASES = [
        'niedrig' => 'low', 'low' => 'low', 'minor' => 'low',
        'normal' => 'normal', 'medium' => 'normal', 'mittel' => 'normal',
        'hoch' => 'high', 'high' => 'high', 'major' => 'high',
        'dringend' => 'urgent', 'urgent' => 'urgent', 'kritisch' => 'urgent', 'critical' => 'urgent', 'blocker' => 'urgent',
    ];

    private const TYPE_ALIASES = [
        'incident' => 'incident', 'störung' => 'incident', 'stoerung' => 'incident', 'ausfall' => 'incident', 'outage' => 'incident',
        'bug' => 'bug', 'fehler' => 'bug', 'error' => 'bug',
        'question' => 'question', 'frage' => 'question',
        'request' => 'request', 'wunsch' => 'request', 'feature' => 'request', 'feature_request' => 'request',
        'other' => 'other', 'sonstiges' => 'other',
    ];

    // ---------------------------------------------------------------- Systeme

    /** @return list<array<string, mixed>> */
    public static function systems(bool $activeOnly = false): array
    {
        return Db::all(
            "SELECT s.*, p.name AS product_name, u.name AS assignee_name,
                    (SELECT COUNT(*) FROM tickets t WHERE t.system_id = s.id AND t.status IN ('new', 'open', 'waiting')) AS open_count
             FROM ticket_systems s LEFT JOIN products p ON p.id = s.product_id LEFT JOIN users u ON u.id = s.default_assignee"
            . ($activeOnly ? ' WHERE s.active = 1' : '') . ' ORDER BY s.name'
        );
    }

    /** @return array<string, mixed> */
    public static function system(int $id): array
    {
        $row = Db::one('SELECT * FROM ticket_systems WHERE id = ?', [$id]);
        if ($row === null) {
            throw new TicketException('System nicht gefunden.');
        }
        return $row;
    }

    /**
     * System anlegen oder ändern.
     * @param array<string, string> $in code, name, description, color, product_id, default_assignee, notify_email, active, jarvis_visible
     */
    public static function saveSystem(?int $id, array $in): int
    {
        $code = strtoupper(trim($in['code'] ?? ''));
        $name = trim(preg_replace('/\s+/u', ' ', $in['name'] ?? '') ?? '');
        if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{1,29}$/', $code)) {
            throw new TicketException('Kürzel: 2 bis 30 Zeichen, nur Buchstaben, Ziffern, - und _ (z. B. ELINA).');
        }
        if ($name === '' || mb_strlen($name) > 120) {
            throw new TicketException('Bitte einen Namen angeben (höchstens 120 Zeichen).');
        }
        $dup = Db::value('SELECT id FROM ticket_systems WHERE code = ? AND id <> ?', [$code, $id ?? 0]);
        if ($dup !== null) {
            throw new TicketException("Das Kürzel $code gibt es schon.");
        }
        $color = trim($in['color'] ?? '');
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            $color = '#0f6cbd';
        }
        $notify = [];
        foreach (preg_split('/[\s,;]+/', mb_strtolower(trim($in['notify_email'] ?? ''))) ?: [] as $addr) {
            if ($addr === '') {
                continue;
            }
            if (!filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                throw new TicketException("Ungültige Adresse: $addr");
            }
            $notify[] = $addr;
        }
        $productId = (int) ($in['product_id'] ?? 0);
        if ($productId && Db::value('SELECT id FROM products WHERE id = ?', [$productId]) === null) {
            throw new TicketException('Produkt nicht gefunden.');
        }
        $assignee = (int) ($in['default_assignee'] ?? 0);
        if ($assignee && Db::value('SELECT id FROM users WHERE id = ? AND active = 1', [$assignee]) === null) {
            throw new TicketException('Unbekannter Benutzer.');
        }
        $data = [
            'code' => $code,
            'name' => $name,
            'description' => mb_substr(trim($in['description'] ?? ''), 0, 255) ?: null,
            'color' => strtolower($color),
            'product_id' => $productId ?: null,
            'default_assignee' => $assignee ?: null,
            'notify_email' => $notify ? implode(', ', array_unique($notify)) : null,
            'active' => ($in['active'] ?? '1') === '1' ? 1 : 0,
            'jarvis_visible' => ($in['jarvis_visible'] ?? '1') === '1' ? 1 : 0,
            'updated_at' => Db::now(),
        ];
        if ($id === null) {
            $id = Db::insert('ticket_systems', $data + ['created_at' => Db::now()]);
            Audit::log('ticket_system_angelegt', 'ticket_system', $id, $code);
        } else {
            self::system($id);
            Db::update('ticket_systems', $id, $data);
            Audit::log('ticket_system_geaendert', 'ticket_system', $id, $code);
        }
        return $id;
    }

    /** Neuen Schlüssel für ein System erzeugen. Er wird nur einmal angezeigt; gespeichert wird der Hash. */
    public static function newKey(int $systemId): string
    {
        $s = self::system($systemId);
        $key = 'tk_' . bin2hex(random_bytes(24));
        Db::update('ticket_systems', $systemId, [
            'key_hash' => hash('sha256', $key),
            'key_hint' => substr($key, 0, 7) . '…' . substr($key, -4),
            'key_created_at' => Db::now(),
            'updated_at' => Db::now(),
        ]);
        Audit::log('ticket_schluessel_neu', 'ticket_system', $systemId, (string) $s['code']);
        return $key;
    }

    public static function revokeKey(int $systemId): void
    {
        $s = self::system($systemId);
        Db::update('ticket_systems', $systemId, ['key_hash' => null, 'key_hint' => null, 'key_created_at' => null, 'updated_at' => Db::now()]);
        Audit::log('ticket_schluessel_widerrufen', 'ticket_system', $systemId, (string) $s['code']);
    }

    /** System zu einem Schlüssel (nur aktive Systeme). @return array<string, mixed>|null */
    public static function systemByKey(string $key): ?array
    {
        if (!preg_match('/^tk_[0-9a-f]{48}$/', $key)) {
            return null;
        }
        $row = Db::one('SELECT * FROM ticket_systems WHERE key_hash = ? AND active = 1', [hash('sha256', $key)]);
        if ($row === null || !hash_equals((string) $row['key_hash'], hash('sha256', $key))) {
            return null;
        }
        Db::run('UPDATE ticket_systems SET last_used_at = ? WHERE id = ?', [Db::now(), $row['id']]);
        return $row;
    }

    // ---------------------------------------------------------------- Tickets

    /**
     * Neues Ticket. Gleiche external_ref vom selben System legt kein zweites Ticket an.
     * @param array<string, mixed> $in title, description, priority, type, category, reporter_name, reporter_email, product, customer_id, external_ref, context
     * @param array<string, mixed>|null $system meldendes System (null = von Hand erfasst)
     * @return array{id: int, number: string, created: bool}
     */
    public static function create(array $in, ?array $system): array
    {
        $str = static fn (mixed $v, int $max): string => mb_substr(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', is_scalar($v) ? (string) $v : '') ?? ''), 0, $max);
        $line = static fn (mixed $v, int $max): string => trim(preg_replace('/\s+/u', ' ', $str($v, $max)) ?? '');

        // Melder darf auch als {"reporter": {"name": …, "email": …}} kommen
        $rep = is_array($in['reporter'] ?? null) ? $in['reporter'] : [];
        $title = $line($in['title'] ?? '', 255);
        $description = str_replace(["\r\n", "\r"], "\n", $str($in['description'] ?? '', 60000));
        $email = mb_strtolower($line($in['reporter_email'] ?? ($rep['email'] ?? ''), 190));
        $name = $line($in['reporter_name'] ?? ($rep['name'] ?? ''), 190);
        $ref = $line($in['external_ref'] ?? '', 190);

        if ($title === '') {
            throw new TicketException('Bitte einen Titel angeben.');
        }
        if (trim($description) === '') {
            throw new TicketException('Bitte eine Beschreibung angeben.');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new TicketException('Die E-Mail-Adresse des Melders ist ungültig.');
        }
        $priority = self::PRIORITY_ALIASES[mb_strtolower($line($in['priority'] ?? '', 20))] ?? null;
        if ($priority === null) {
            if ($line($in['priority'] ?? '', 20) !== '') {
                throw new TicketException('Unbekannte Priorität (erlaubt: low, normal, high, urgent).');
            }
            $priority = 'normal';
        }
        $type = self::TYPE_ALIASES[mb_strtolower($line($in['type'] ?? '', 30))] ?? null;
        if ($type === null) {
            if ($line($in['type'] ?? '', 30) !== '') {
                throw new TicketException('Unbekannte Art (erlaubt: incident, bug, question, request, other).');
            }
            $type = 'other';
        }

        $systemId = $system !== null ? (int) $system['id'] : null;
        if ($ref !== '' && $systemId !== null) {
            $existing = Db::one('SELECT id, number FROM tickets WHERE system_id = ? AND external_ref = ?', [$systemId, $ref]);
            if ($existing !== null) {
                return ['id' => (int) $existing['id'], 'number' => (string) $existing['number'], 'created' => false];
            }
        }

        $productId = null;
        $product = $line($in['product'] ?? '', 60);
        if ($product !== '') {
            $p = ctype_digit($product)
                ? Db::value('SELECT id FROM products WHERE id = ?', [(int) $product])
                : Db::value('SELECT id FROM products WHERE code = ?', [strtoupper($product)]);
            $productId = $p === null ? null : (int) $p;
        }
        if ($productId === null && $system !== null && $system['product_id'] !== null) {
            $productId = (int) $system['product_id'];
        }

        $customerId = null;
        if (isset($in['customer_id']) && (int) $in['customer_id'] > 0) {
            $customerId = Db::value('SELECT id FROM customers WHERE id = ?', [(int) $in['customer_id']]);
            if ($customerId === null) {
                throw new TicketException('Kunde nicht gefunden.');
            }
            $customerId = (int) $customerId;
        } elseif ($email !== '') {
            $c = Db::value('SELECT id FROM customers WHERE email = ? ORDER BY id LIMIT 1', [$email])
                ?? Db::value('SELECT p.customer_id FROM licenses l JOIN license_packages p ON p.id = l.package_id WHERE l.email = ? ORDER BY l.id DESC LIMIT 1', [$email]);
            $customerId = $c === null ? null : (int) $c;
        }

        $now = Db::now();
        $id = Db::insert('tickets', [
            'system_id' => $systemId,
            'external_ref' => $ref !== '' ? $ref : null,
            'type' => $type,
            'priority' => $priority,
            'status' => 'new',
            'title' => $title,
            'description' => $description,
            'category' => $line($in['category'] ?? '', 60) ?: null,
            'reporter_name' => $name ?: null,
            'reporter_email' => $email ?: null,
            'customer_id' => $customerId,
            'product_id' => $productId,
            'assigned_to' => $system !== null && $system['default_assignee'] !== null ? (int) $system['default_assignee'] : null,
            'context' => self::encodeContext($in['context'] ?? null),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $number = self::numberFor($id);
        Db::run('UPDATE tickets SET number = ? WHERE id = ?', [$number, $id]);
        Audit::log('ticket_eingegangen', 'ticket', $id, $number . ' · ' . ($system['code'] ?? 'manuell') . ' · ' . $priority);

        $t = self::find($id);
        foreach (self::notifyAddresses($system) as $to) {
            Mailer::sendTemplate($to, 'ticket_notify', self::vars($t), $email !== '' ? $email : null);
        }
        return ['id' => $id, 'number' => $number, 'created' => true];
    }

    /** Zusatzangaben der Systeme (Version, Seite, Benutzer, Fehlercode …): flach, kurz, nur Text. */
    public static function encodeContext(mixed $ctx): ?string
    {
        if (!is_array($ctx) || $ctx === []) {
            return null;
        }
        $out = [];
        foreach ($ctx as $k => $v) {
            if (count($out) >= 30) {
                break;
            }
            $k = mb_substr(trim((string) preg_replace('/[^\p{L}\p{N}_.\- ]/u', '', (string) $k)), 0, 60);
            if ($k === '' || $v === null) {
                continue;
            }
            $v = is_scalar($v) ? (is_bool($v) ? ($v ? 'ja' : 'nein') : (string) $v) : (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '';
            $out[$k] = mb_strlen($v) > 2000 ? mb_substr($v, 0, 1999) . '…' : $v;
        }
        return $out ? json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
    }

    /** @return array<string, string> */
    public static function context(array $t): array
    {
        $c = json_decode((string) ($t['context'] ?? ''), true);
        return is_array($c) ? array_map('strval', $c) : [];
    }

    public static function numberFor(int $id): string
    {
        return sprintf('T-%s-%04d', date('Y'), $id);
    }

    /** @return array<string, mixed> */
    public static function find(int $id): array
    {
        $row = Db::one(
            'SELECT t.*, s.code AS system_code, s.name AS system_name, s.color AS system_color,
                    p.name AS product_name, c.name AS customer_name, u.name AS assigned_name, u.email AS assigned_email
             FROM tickets t
             LEFT JOIN ticket_systems s ON s.id = t.system_id
             LEFT JOIN products p ON p.id = t.product_id
             LEFT JOIN customers c ON c.id = t.customer_id
             LEFT JOIN users u ON u.id = t.assigned_to
             WHERE t.id = ?',
            [$id]
        );
        if ($row === null) {
            throw new TicketException('Ticket nicht gefunden.');
        }
        return $row;
    }

    /** Ticket eines Systems über Nummer oder eigene Referenz. Andere Systeme sehen es nicht. */
    public static function findForSystem(int $systemId, string $numberOrRef): ?array
    {
        $id = Db::value('SELECT id FROM tickets WHERE system_id = ? AND (number = ? OR external_ref = ?) ORDER BY id LIMIT 1', [$systemId, $numberOrRef, $numberOrRef]);
        return $id === null ? null : self::find((int) $id);
    }

    public static function setStatus(int $id, string $status, ?int $userId): void
    {
        if (!isset(self::STATUS[$status])) {
            throw new TicketException('Unbekannter Status.');
        }
        $t = self::find($id);
        if ($t['status'] === $status) {
            return;
        }
        $now = Db::now();
        $resolved = in_array($status, ['resolved', 'closed'], true) ? ($t['resolved_at'] ?? $now) : null;
        Db::run('UPDATE tickets SET status = ?, resolved_at = ?, updated_at = ? WHERE id = ?', [$status, $resolved, $now, $id]);
        self::event($id, 'status', self::STATUS[$t['status']] . ' → ' . self::STATUS[$status], $userId, null, true);
        Audit::log('ticket_status', 'ticket', $id, $status);
    }

    public static function setPriority(int $id, string $priority, ?int $userId): void
    {
        if (!isset(self::PRIORITY[$priority])) {
            throw new TicketException('Unbekannte Priorität.');
        }
        $t = self::find($id);
        if ($t['priority'] === $priority) {
            return;
        }
        Db::run('UPDATE tickets SET priority = ?, updated_at = ? WHERE id = ?', [$priority, Db::now(), $id]);
        self::event($id, 'priority', self::PRIORITY[$t['priority']] . ' → ' . self::PRIORITY[$priority], $userId);
        Audit::log('ticket_prioritaet', 'ticket', $id, $priority);
    }

    public static function assign(int $id, ?int $assignee, ?int $userId): void
    {
        $t = self::find($id);
        $user = null;
        if ($assignee !== null) {
            $user = Db::one('SELECT id, name, email FROM users WHERE id = ? AND active = 1', [$assignee]);
            if ($user === null) {
                throw new TicketException('Unbekannter Benutzer.');
            }
        }
        if ((int) $t['assigned_to'] === (int) $assignee) {
            return;
        }
        $status = $t['status'] === 'new' && $assignee !== null && $assignee === $userId ? 'open' : (string) $t['status'];
        Db::run('UPDATE tickets SET assigned_to = ?, status = ?, updated_at = ? WHERE id = ?', [$assignee, $status, Db::now(), $id]);
        self::event($id, 'assign', $user === null ? 'niemand' : (string) $user['name'], $userId);
        Audit::log('ticket_zugewiesen', 'ticket', $id, (string) ($user['name'] ?? ''));
        // Wer ein Ticket von jemand anderem bekommt, erfährt es per E-Mail
        if ($user !== null && $assignee !== $userId && filter_var((string) $user['email'], FILTER_VALIDATE_EMAIL)) {
            $by = $userId !== null ? (string) Db::value('SELECT name FROM users WHERE id = ?', [$userId]) : 'automatisch';
            Mailer::sendTemplate((string) $user['email'], 'ticket_assigned', self::vars(self::find($id)) + ['zugewiesen_von' => $by]);
        }
    }

    public static function linkCustomer(int $id, ?int $customerId, ?int $userId): void
    {
        self::find($id);
        if ($customerId !== null && Db::value('SELECT id FROM customers WHERE id = ?', [$customerId]) === null) {
            throw new TicketException('Kunde nicht gefunden.');
        }
        Db::run('UPDATE tickets SET customer_id = ?, updated_at = ? WHERE id = ?', [$customerId, Db::now(), $id]);
        Audit::log('ticket_kunde', 'ticket', $id, (string) $customerId);
    }

    public static function note(int $id, string $text, ?int $userId): void
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if ($text === '') {
            throw new TicketException('Die Notiz ist leer.');
        }
        self::find($id);
        self::event($id, 'note', mb_substr($text, 0, 20000), $userId);
        Db::run('UPDATE tickets SET updated_at = ? WHERE id = ?', [Db::now(), $id]);
    }

    /**
     * Antwort an den Melder. Sie ist für das meldende System über die Schnittstelle sichtbar
     * und geht auf Wunsch zusätzlich per E-Mail (Vorlage „Ticket: Antwort“).
     * @return bool true, wenn eine E-Mail gesendet wurde
     */
    public static function reply(int $id, string $text, ?int $userId, bool $sendMail = true, ?string $newStatus = null): bool
    {
        $t = self::find($id);
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if ($text === '') {
            throw new TicketException('Die Antwort ist leer.');
        }
        if ($newStatus !== null && !isset(self::STATUS[$newStatus])) {
            throw new TicketException('Unbekannter Status.');
        }
        $mailed = false;
        if ($sendMail && !empty($t['reporter_email'])) {
            $mailed = Mailer::sendTemplate((string) $t['reporter_email'], 'ticket_reply', self::vars($t) + ['antwort' => $text], self::replyAddress());
            if (!$mailed) {
                throw new TicketException('Die Antwort konnte nicht per E-Mail gesendet werden.');
            }
        }
        $author = $userId !== null ? (string) Db::value('SELECT name FROM users WHERE id = ?', [$userId]) : null;
        self::event($id, 'reply', mb_substr($text, 0, 20000), $userId, null, true, $author);
        $now = Db::now();
        Db::run('UPDATE tickets SET first_response_at = COALESCE(first_response_at, ?), updated_at = ? WHERE id = ?', [$now, $now, $id]);
        $status = $newStatus ?? (in_array($t['status'], ['new', 'open'], true) ? 'waiting' : (string) $t['status']);
        self::setStatus($id, $status, $userId);
        Audit::log('ticket_beantwortet', 'ticket', $id, (string) $t['number'] . ($mailed ? ' · per E-Mail' : ''));
        return $mailed;
    }

    /** Nachtrag vom meldenden System (z. B. weitere Info des Benutzers). Holt erledigte Tickets zurück. */
    public static function comment(int $id, string $text, int $systemId, string $author = ''): void
    {
        $t = self::find($id);
        $text = trim(str_replace(["\r\n", "\r"], "\n", preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? ''));
        if ($text === '') {
            throw new TicketException('Der Nachtrag ist leer.');
        }
        $author = mb_substr(trim(preg_replace('/\s+/u', ' ', $author) ?? ''), 0, 190);
        self::event($id, 'comment', mb_substr($text, 0, 20000), null, $systemId, true, $author !== '' ? $author : null);
        Db::run('UPDATE tickets SET updated_at = ? WHERE id = ?', [Db::now(), $id]);
        if (in_array($t['status'], ['waiting', 'resolved', 'closed'], true)) {
            self::setStatus($id, 'open', null);
        }
        Audit::log('ticket_nachtrag', 'ticket', $id, (string) $t['number']);
    }

    /** @return list<array<string, mixed>> */
    public static function events(int $id, bool $publicOnly = false): array
    {
        return Db::all(
            'SELECT e.*, u.name AS user_name, s.name AS system_name FROM ticket_events e
             LEFT JOIN users u ON u.id = e.user_id LEFT JOIN ticket_systems s ON s.id = e.system_id
             WHERE e.ticket_id = ?' . ($publicOnly ? ' AND e.public = 1' : '') . ' ORDER BY e.id',
            [$id]
        );
    }

    /** Was ein System über die Schnittstelle von seinem Ticket sieht: keine internen Notizen, keine Zuständigen. @return array<string, mixed> */
    public static function forApi(array $t): array
    {
        $iso = static fn (?string $v): ?string => $v ? gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($v . ' UTC')) : null;
        $events = [];
        foreach (self::events((int) $t['id'], true) as $e) {
            $events[] = [
                'type' => (string) $e['type'],
                'author' => (string) ($e['author'] ?? ($e['type'] === 'status' ? 'WEITBLICK' : '')),
                'body' => (string) $e['body'],
                'created_at' => $iso($e['created_at']),
            ];
        }
        return [
            'number' => (string) $t['number'],
            'external_ref' => $t['external_ref'],
            'title' => (string) $t['title'],
            'type' => (string) $t['type'],
            'priority' => (string) $t['priority'],
            'status' => (string) $t['status'],
            'status_label' => self::STATUS[$t['status']] ?? (string) $t['status'],
            'open' => in_array($t['status'], self::OPEN, true),
            'created_at' => $iso($t['created_at']),
            'updated_at' => $iso($t['updated_at']),
            'resolved_at' => $iso($t['resolved_at']),
            'events' => $events,
        ];
    }

    /** Empfänger für neue Tickets: Adressen beim System, sonst allgemeine Einstellung, sonst alle Admins; dazu der Standard-Zuständige. @return list<string> */
    public static function notifyAddresses(?array $system): array
    {
        $set = trim((string) ($system['notify_email'] ?? ''));
        if ($set === '') {
            $set = Settings::get('ticket.notify_email');
        }
        if ($set !== '') {
            $list = preg_split('/[\s,;]+/', mb_strtolower($set)) ?: [];
        } else {
            $list = array_map('strval', array_column(Db::all("SELECT email FROM users WHERE active = 1 AND role = 'admin'"), 'email'));
        }
        if ($system !== null && $system['default_assignee'] !== null) {
            $list[] = mb_strtolower((string) Db::value('SELECT email FROM users WHERE id = ? AND active = 1', [(int) $system['default_assignee']]));
        }
        return array_values(array_unique(array_filter($list, static fn ($e) => (bool) filter_var($e, FILTER_VALIDATE_EMAIL))));
    }

    /** Antworten der Melder sollen im Anfragen-Postfach landen, wenn es eingerichtet ist. */
    private static function replyAddress(): ?string
    {
        $box = Settings::get('inquiry.imap_user');
        return Settings::get('inquiry.imap_enabled') === '1' && filter_var($box, FILTER_VALIDATE_EMAIL) ? $box : null;
    }

    /** @param array<string, mixed> $t @return array<string, string> */
    public static function vars(array $t): array
    {
        $ctx = '';
        foreach (self::context($t) as $k => $v) {
            $ctx .= $k . ': ' . $v . "\n";
        }
        return [
            'nummer' => (string) $t['number'],
            'titel' => (string) $t['title'],
            'beschreibung' => (string) $t['description'],
            'system' => (string) ($t['system_name'] ?? '') ?: 'Manuell erfasst',
            'prioritaet' => self::PRIORITY[$t['priority']] ?? (string) $t['priority'],
            'art' => self::TYPES[$t['type']] ?? (string) $t['type'],
            'status' => self::STATUS[$t['status']] ?? (string) $t['status'],
            'melder' => (string) ($t['reporter_name'] ?: $t['reporter_email'] ?: ''),
            'email' => (string) ($t['reporter_email'] ?? ''),
            'kunde' => (string) ($t['customer_name'] ?? ''),
            'kontext' => rtrim($ctx),
            'link' => Http::absoluteUrl('/tickets/' . $t['id']),
        ];
    }

    private static function event(int $id, string $type, string $body, ?int $userId, ?int $systemId = null, bool $public = false, ?string $author = null): void
    {
        Db::insert('ticket_events', [
            'ticket_id' => $id,
            'user_id' => $userId,
            'system_id' => $systemId,
            'type' => $type,
            'public' => $public ? 1 : 0,
            'author' => $author,
            'body' => $body,
            'created_at' => Db::now(),
        ]);
    }
}

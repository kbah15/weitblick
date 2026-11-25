<?php
declare(strict_types=1);

namespace Admincenter\Jarvis;

use Admincenter\Core\Audit;
use Admincenter\Core\Db;
use Admincenter\Core\Http;
use Admincenter\Core\Mailer;
use Admincenter\Core\Settings;
use Admincenter\Inquiries\InquiryService;
use Admincenter\Calendar\CalendarService;
use DateTimeImmutable;

/**
 * JARVIS-Anbindung: Zugangsschlüssel für den JARVIS-Dienst, Vorschläge (JARVIS schlägt vor, ein Mensch entscheidet),
 * Suche über Kunden, Anfragen, Angebote, Aufträge und Lizenzen sowie das Tagesbriefing per E-Mail.
 * Kontext ist immer WEITBLICK: das Admincenter enthält und liefert keine privaten oder politischen Daten.
 */
final class JarvisService
{
    public const CONTEXT = 'WEITBLICK';
    public const KINDS = ['reply' => 'Antwortentwurf', 'note' => 'Notiz'];
    public const STATUS = ['open' => 'Offen', 'accepted' => 'Übernommen', 'dismissed' => 'Verworfen'];

    // ---------------------------------------------------------------- Zugangsschlüssel

    /** Neuen Schlüssel erzeugen; nur der Hash wird gespeichert, der Klartext wird einmal angezeigt. */
    public static function newToken(): string
    {
        $token = 'jv_' . bin2hex(random_bytes(24));
        Settings::set('jarvis.token_hash', hash('sha256', $token));
        Settings::set('jarvis.token_created', Db::now());
        Settings::set('jarvis.last_access', '');
        Audit::log('jarvis_schluessel_neu');
        return $token;
    }

    public static function revokeToken(): void
    {
        Settings::set('jarvis.token_hash', '');
        Settings::set('jarvis.token_created', '');
        Audit::log('jarvis_schluessel_widerrufen');
    }

    public static function hasToken(): bool
    {
        return Settings::get('jarvis.token_hash') !== '';
    }

    public static function checkToken(string $token): bool
    {
        $hash = Settings::get('jarvis.token_hash');
        if ($hash === '' || $token === '' || !str_starts_with($token, 'jv_')) {
            return false;
        }
        if (!hash_equals($hash, hash('sha256', $token))) {
            return false;
        }
        Settings::set('jarvis.last_access', Db::now());
        return true;
    }

    // ---------------------------------------------------------------- Vorschläge

    /**
     * Vorschlag anlegen. Mit `ref` wird derselbe Vorschlag nur einmal angelegt (Wiederholschutz).
     * @param array<string, mixed> $in kind, title, body, inquiry_id, customer_id, sources[{title,url}], ref
     * @return array{id: int, created: bool}
     */
    public static function suggest(array $in): array
    {
        $kind = (string) ($in['kind'] ?? '');
        $title = trim(preg_replace('/\s+/u', ' ', (string) ($in['title'] ?? '')) ?? '');
        $body = trim(str_replace(["\r\n", "\r"], "\n", (string) ($in['body'] ?? '')));
        $inquiryId = (int) ($in['inquiry_id'] ?? 0) ?: null;
        $customerId = (int) ($in['customer_id'] ?? 0) ?: null;
        $ref = trim((string) ($in['ref'] ?? '')) ?: null;
        if (!isset(self::KINDS[$kind])) {
            throw new JarvisException('kind muss reply oder note sein.');
        }
        if ($title === '' || mb_strlen($title) > 255) {
            throw new JarvisException('title fehlt oder ist länger als 255 Zeichen.');
        }
        if ($body === '' || mb_strlen($body) > 10000) {
            throw new JarvisException('body fehlt oder ist länger als 10000 Zeichen.');
        }
        if ($ref !== null && !preg_match('/^[A-Za-z0-9._:-]{1,100}$/', $ref)) {
            throw new JarvisException('ref darf nur Buchstaben, Ziffern und . _ : - enthalten (höchstens 100).');
        }
        if ($inquiryId !== null && Db::value('SELECT id FROM inquiries WHERE id = ?', [$inquiryId]) === null) {
            throw new JarvisException('Anfrage nicht gefunden.');
        }
        if ($customerId !== null && Db::value('SELECT id FROM customers WHERE id = ?', [$customerId]) === null) {
            throw new JarvisException('Kunde nicht gefunden.');
        }
        if ($kind === 'reply' && ($inquiryId === null || (string) Db::value('SELECT email FROM inquiries WHERE id = ?', [$inquiryId]) === '')) {
            throw new JarvisException('Ein Antwortentwurf braucht eine Anfrage mit E-Mail-Adresse.');
        }
        if ($kind === 'note' && $inquiryId === null && $customerId === null) {
            throw new JarvisException('Eine Notiz braucht eine Anfrage oder einen Kunden.');
        }
        $sources = [];
        foreach (is_array($in['sources'] ?? null) ? array_slice($in['sources'], 0, 10) : [] as $s) {
            $url = is_array($s) ? trim((string) ($s['url'] ?? '')) : '';
            $st = is_array($s) ? trim((string) ($s['title'] ?? '')) : '';
            if ($url !== '' && !preg_match('#^https?://#i', $url)) {
                throw new JarvisException('Quellen dürfen nur http(s)-Adressen sein.');
            }
            if ($url !== '' || $st !== '') {
                $sources[] = ['title' => mb_substr($st !== '' ? $st : $url, 0, 200), 'url' => mb_substr($url, 0, 500)];
            }
        }
        if ($ref !== null && ($existing = Db::value('SELECT id FROM jarvis_suggestions WHERE ref = ?', [$ref])) !== null) {
            return ['id' => (int) $existing, 'created' => false];
        }
        $id = Db::insert('jarvis_suggestions', [
            'kind' => $kind,
            'title' => $title,
            'body' => $body,
            'inquiry_id' => $inquiryId,
            'customer_id' => $customerId,
            'sources' => $sources ? json_encode($sources, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            'ref' => $ref,
            'status' => 'open',
            'created_at' => Db::now(),
        ]);
        Audit::log('jarvis_vorschlag', 'jarvis', $id, mb_substr($title, 0, 120));
        return ['id' => $id, 'created' => true];
    }

    /** @return array<string, mixed>|null */
    public static function suggestion(int $id): ?array
    {
        $s = Db::one(
            'SELECT s.*, i.number AS inquiry_number, i.subject AS inquiry_subject, c.name AS customer_name, u.name AS decided_name
             FROM jarvis_suggestions s LEFT JOIN inquiries i ON i.id = s.inquiry_id LEFT JOIN customers c ON c.id = s.customer_id
             LEFT JOIN users u ON u.id = s.decided_by WHERE s.id = ?',
            [$id]
        );
        return $s ? self::decode($s) : null;
    }

    /** @return list<array<string, mixed>> */
    public static function suggestions(string $status = 'open', int $limit = 50): array
    {
        $rows = Db::all(
            'SELECT s.*, i.number AS inquiry_number, i.subject AS inquiry_subject, c.name AS customer_name, u.name AS decided_name
             FROM jarvis_suggestions s LEFT JOIN inquiries i ON i.id = s.inquiry_id LEFT JOIN customers c ON c.id = s.customer_id
             LEFT JOIN users u ON u.id = s.decided_by WHERE s.status ' . ($status === 'open' ? "= 'open'" : "<> 'open'") . ' ORDER BY s.id DESC LIMIT ' . max(1, min(200, $limit))
        );
        return array_map([self::class, 'decode'], $rows);
    }

    /**
     * Vorschlag übernehmen. Ein Antwortentwurf wird NICHT gesendet: er landet im Antwortfeld der Anfrage
     * und wird erst mit „Antwort senden“ verschickt. Eine Notiz wird bei der Anfrage bzw. dem Kunden gespeichert.
     * @return string Pfad, auf den weitergeleitet wird
     */
    public static function accept(int $id, ?int $userId): string
    {
        $s = self::open($id);
        if ($s['kind'] === 'reply') {
            $path = '/anfragen/' . $s['inquiry_id'] . '?vorschlag=' . $id;
        } elseif ($s['inquiry_id']) {
            InquiryService::note((int) $s['inquiry_id'], "Notiz von JARVIS: " . $s['title'] . "\n\n" . $s['body'], $userId);
            $path = '/anfragen/' . $s['inquiry_id'];
        } else {
            $notes = (string) Db::value('SELECT notes FROM customers WHERE id = ?', [$s['customer_id']]);
            $add = date('d.m.Y') . ' · JARVIS: ' . $s['title'] . "\n" . $s['body'];
            Db::run('UPDATE customers SET notes = ?, updated_at = ? WHERE id = ?', [trim($notes . "\n\n" . $add), Db::now(), $s['customer_id']]);
            $path = '/kunden/' . $s['customer_id'];
        }
        Db::run("UPDATE jarvis_suggestions SET status = 'accepted', decided_at = ?, decided_by = ? WHERE id = ?", [Db::now(), $userId, $id]);
        Audit::log('jarvis_vorschlag_uebernommen', 'jarvis', $id, mb_substr((string) $s['title'], 0, 120));
        return $path;
    }

    public static function dismiss(int $id, ?int $userId): void
    {
        $s = self::open($id);
        Db::run("UPDATE jarvis_suggestions SET status = 'dismissed', decided_at = ?, decided_by = ? WHERE id = ?", [Db::now(), $userId, $id]);
        Audit::log('jarvis_vorschlag_verworfen', 'jarvis', $id, mb_substr((string) $s['title'], 0, 120));
    }

    /** Antwortentwurf für das Antwortfeld einer Anfrage (nur offene oder gerade übernommene Entwürfe dieser Anfrage). */
    public static function replyDraft(int $suggestionId, int $inquiryId): ?string
    {
        $v = Db::value("SELECT body FROM jarvis_suggestions WHERE id = ? AND inquiry_id = ? AND kind = 'reply'", [$suggestionId, $inquiryId]);
        return $v === null ? null : (string) $v;
    }

    /** @return array<string, mixed> */
    private static function open(int $id): array
    {
        $s = self::suggestion($id);
        if ($s === null) {
            throw new JarvisException('Vorschlag nicht gefunden.');
        }
        if ($s['status'] !== 'open') {
            throw new JarvisException('Über diesen Vorschlag wurde schon entschieden.');
        }
        return $s;
    }

    /** @param array<string, mixed> $s @return array<string, mixed> */
    private static function decode(array $s): array
    {
        $src = $s['sources'] ? json_decode((string) $s['sources'], true) : [];
        $s['sources'] = is_array($src) ? $src : [];
        return $s;
    }

    // ---------------------------------------------------------------- Suche

    /**
     * Suche über Kunden, Anfragen, Tickets, Angebote, Aufträge und Lizenzen (Name, E-Mail, Nummer, Betreff, Titel).
     * @return list<array{type: string, label: string, text: string, detail: string, path: string}>
     */
    public static function search(string $q, int $limit = 10, bool $forJarvis = false): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            return [];
        }
        $like = '%' . strtr($q, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
        $out = [];
        $add = static function (string $type, string $label, array $rows, callable $map) use (&$out): void {
            foreach ($rows as $r) {
                [$text, $detail, $path] = $map($r);
                $out[] = ['type' => $type, 'label' => $label, 'text' => $text, 'detail' => $detail, 'path' => $path];
            }
        };
        $n = max(1, min(50, $limit));
        $add('kunde', 'Kunde', Db::all("SELECT id, name, email, contact_person FROM customers WHERE name LIKE ? OR email LIKE ? OR contact_person LIKE ? ORDER BY name LIMIT $n", [$like, $like, $like]),
            static fn ($r) => [(string) $r['name'], trim(($r['contact_person'] ?? '') . ' ' . ($r['email'] ?? '')), '/kunden/' . $r['id']]);
        $add('anfrage', 'Anfrage', Db::all("SELECT id, number, subject, name, company, email, status FROM inquiries WHERE status <> 'spam' AND (number LIKE ? OR subject LIKE ? OR name LIKE ? OR company LIKE ? OR email LIKE ?) ORDER BY received_at DESC LIMIT $n", [$like, $like, $like, $like, $like]),
            static fn ($r) => [$r['number'] . ' · ' . $r['subject'], trim(($r['company'] ?: $r['name']) . ' · ' . (InquiryService::STATUS[$r['status']] ?? $r['status']), ' ·'), '/anfragen/' . $r['id']]);
        $add('ticket', 'Ticket', Db::all("SELECT t.id, t.number, t.title, t.status, t.priority, s.name AS system_name FROM tickets t LEFT JOIN ticket_systems s ON s.id = t.system_id WHERE (t.number LIKE ? OR t.title LIKE ? OR t.reporter_name LIKE ? OR t.reporter_email LIKE ? OR t.external_ref LIKE ?)" . ($forJarvis ? ' AND (t.system_id IS NULL OR s.jarvis_visible = 1)' : '') . " ORDER BY t.id DESC LIMIT $n", [$like, $like, $like, $like, $like]),
            static fn ($r) => [$r['number'] . ' · ' . $r['title'], trim(($r['system_name'] ?: 'manuell') . ' · ' . (\Admincenter\Tickets\TicketService::STATUS[$r['status']] ?? $r['status']) . ' · ' . (\Admincenter\Tickets\TicketService::PRIORITY[$r['priority']] ?? $r['priority'])), '/tickets/' . $r['id']]);
        $add('angebot', 'Angebot', Db::all("SELECT id, number, title, status, gross_total FROM quotes WHERE number LIKE ? OR title LIKE ? OR recipient LIKE ? OR email LIKE ? ORDER BY id DESC LIMIT $n", [$like, $like, $like, $like]),
            static fn ($r) => [$r['number'] . ' · ' . $r['title'], (\Admincenter\Sales\SalesService::QUOTE_STATUS[$r['status']] ?? $r['status']) . ' · ' . \Admincenter\Sales\SalesService::money($r['gross_total']), '/angebote/' . $r['id']]);
        $add('auftrag', 'Auftrag', Db::all("SELECT id, number, title, status FROM orders WHERE number LIKE ? OR title LIKE ? ORDER BY id DESC LIMIT $n", [$like, $like]),
            static fn ($r) => [$r['number'] . ' · ' . $r['title'], \Admincenter\Sales\SalesService::ORDER_STATUS[$r['status']] ?? $r['status'], '/auftraege/' . $r['id']]);
        $add('lizenz', 'Lizenz', Db::all("SELECT l.package_id, l.email, l.status, pr.name AS product FROM licenses l JOIN license_packages p ON p.id = l.package_id JOIN products pr ON pr.id = p.product_id WHERE l.email LIKE ? ORDER BY l.id DESC LIMIT $n", [$like]),
            static fn ($r) => [$r['product'] . ' · ' . $r['email'], (string) $r['status'], '/lizenzen/' . $r['package_id']]);
        return $out;
    }

    // ---------------------------------------------------------------- Tagesbriefing per E-Mail

    public static function briefingDue(?DateTimeImmutable $now = null): bool
    {
        $now = ($now ?? new DateTimeImmutable('now', CalendarService::tz()))->setTimezone(CalendarService::tz());
        $to = Settings::get('jarvis.briefing_email');
        return Settings::get('jarvis.briefing_enabled') === '1'
            && filter_var($to, FILTER_VALIDATE_EMAIL) !== false
            && (int) $now->format('G') >= (int) Settings::get('jarvis.briefing_hour', '7')
            && Settings::get('jarvis.briefing_last') !== $now->format('Y-m-d');
    }

    /** Briefing senden, wenn es heute fällig ist (Cronjob oder Aufruf des Cockpits). */
    public static function sendBriefingIfDue(?DateTimeImmutable $now = null): bool
    {
        if (!self::briefingDue($now)) {
            return false;
        }
        $now = ($now ?? new DateTimeImmutable('now', CalendarService::tz()))->setTimezone(CalendarService::tz());
        // zuerst merken, damit parallele Aufrufe nicht doppelt senden
        Settings::set('jarvis.briefing_last', $now->format('Y-m-d'));
        return self::sendBriefing(Settings::get('jarvis.briefing_email'), $now);
    }

    public static function sendBriefing(string $to, ?DateTimeImmutable $now = null): bool
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new JarvisException('Bitte eine gültige E-Mail-Adresse für das Briefing angeben.');
        }
        $b = Briefing::build($now);
        return Mailer::sendTemplate($to, 'jarvis_briefing', [
            'zusammenfassung' => $b['summary'],
            'briefing' => $b['count'] ? Briefing::text($b) : 'Keine offenen Punkte.',
            'anzahl' => (string) $b['count'],
            'link' => Http::absoluteUrl('/jarvis'),
        ]);
    }
}

<?php
declare(strict_types=1);

namespace Admincenter\Calendar;

use Admincenter\Core\Audit;
use Admincenter\Core\Db;
use Admincenter\Core\Secret;
use Admincenter\Core\Settings;
use DateTimeImmutable;
use DateTimeZone;

/** Termine: eigene Termine im Admincenter und abonnierte Kalender aus Outlook und Google. */
final class CalendarService
{
    public const PROVIDERS = ['outlook' => 'Outlook / Microsoft 365', 'google' => 'Google Kalender', 'ics' => 'Anderer Kalender (ICS)'];
    public const SYNC_MINUTES = 15;
    /** Abgleich-Zeitraum: 31 Tage zurück, 13 Monate voraus */
    private const PAST_DAYS = 31;
    private const FUTURE_DAYS = 400;
    private const MAX_BYTES = 10 * 1024 * 1024;

    /** @var (callable(string): string)|null nur für Tests: lädt eine ICS-Adresse */
    public static $fetcher = null;

    public static function tz(): DateTimeZone
    {
        return new DateTimeZone(date_default_timezone_get());
    }

    /**
     * Eigenen Termin anlegen oder ändern.
     * @param array<string, mixed> $in title, date, start, end, all_day, end_date, location, description, customer_id, inquiry_id
     */
    public static function save(?int $id, array $in, ?int $userId): int
    {
        $title = trim(preg_replace('/\s+/u', ' ', (string) ($in['title'] ?? '')) ?? '');
        if ($title === '') {
            throw new CalendarException('Bitte einen Titel angeben.');
        }
        $allDay = !empty($in['all_day']);
        $tz = self::tz();
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($in['date'] ?? ''), $tz);
        if (!$date) {
            throw new CalendarException('Bitte ein gültiges Datum angeben.');
        }
        if ($allDay) {
            $endDate = ($in['end_date'] ?? '') !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', (string) $in['end_date'], $tz) : $date;
            if (!$endDate || $endDate < $date) {
                throw new CalendarException('Das Enddatum liegt vor dem Beginn.');
            }
            $start = $date;
            $end = $endDate->modify('+1 day');
        } else {
            $start = self::time($date, (string) ($in['start'] ?? ''));
            $endRaw = (string) ($in['end'] ?? '');
            $end = $start === null ? null : ($endRaw === '' ? $start->modify('+1 hour') : self::time($date, $endRaw));
            if ($start === null || $end === null) {
                throw new CalendarException('Bitte Uhrzeiten wie 09:30 angeben.');
            }
            if ($end <= $start) {
                throw new CalendarException('Das Ende muss nach dem Beginn liegen.');
            }
        }
        $customerId = (int) ($in['customer_id'] ?? 0) ?: null;
        $inquiryId = (int) ($in['inquiry_id'] ?? 0) ?: null;
        if ($customerId !== null && Db::value('SELECT id FROM customers WHERE id = ?', [$customerId]) === null) {
            throw new CalendarException('Kunde nicht gefunden.');
        }
        if ($inquiryId !== null && Db::value('SELECT id FROM inquiries WHERE id = ?', [$inquiryId]) === null) {
            throw new CalendarException('Anfrage nicht gefunden.');
        }
        $utc = new DateTimeZone('UTC');
        $now = Db::now();
        $data = [
            'title' => mb_substr($title, 0, 255),
            'location' => mb_substr(trim((string) ($in['location'] ?? '')), 0, 255) ?: null,
            'description' => mb_substr(trim(str_replace("\r\n", "\n", (string) ($in['description'] ?? ''))), 0, 20000) ?: null,
            'starts_at' => $start->setTimezone($utc)->format('Y-m-d H:i:s'),
            'ends_at' => $end->setTimezone($utc)->format('Y-m-d H:i:s'),
            'all_day' => $allDay ? 1 : 0,
            'customer_id' => $customerId,
            'inquiry_id' => $inquiryId,
            'updated_at' => $now,
        ];
        if ($id === null) {
            $id = Db::insert('calendar_events', $data + ['created_by' => $userId, 'created_at' => $now, 'uid' => bin2hex(random_bytes(12)) . '@admincenter']);
            Audit::log('termin_angelegt', 'calendar_event', $id, $data['title']);
        } else {
            self::own($id);
            Db::update('calendar_events', $id, $data);
            Audit::log('termin_geaendert', 'calendar_event', $id, $data['title']);
        }
        return $id;
    }

    public static function delete(int $id): void
    {
        $ev = self::own($id);
        Db::run('DELETE FROM calendar_events WHERE id = ?', [$id]);
        Audit::log('termin_geloescht', 'calendar_event', $id, (string) $ev['title']);
    }

    /** @return array<string, mixed> */
    public static function find(int $id): array
    {
        $row = Db::one(
            'SELECT e.*, f.name AS feed_name, f.color AS feed_color, c.name AS customer_name, i.number AS inquiry_number, i.subject AS inquiry_subject
             FROM calendar_events e
             LEFT JOIN calendar_feeds f ON f.id = e.feed_id
             LEFT JOIN customers c ON c.id = e.customer_id
             LEFT JOIN inquiries i ON i.id = e.inquiry_id
             WHERE e.id = ?',
            [$id]
        );
        if ($row === null) {
            throw new CalendarException('Termin nicht gefunden.');
        }
        return $row;
    }

    /** @return array<string, mixed> */
    private static function own(int $id): array
    {
        $ev = self::find($id);
        if ($ev['feed_id'] !== null) {
            throw new CalendarException('Termine aus Outlook oder Google bitte dort ändern.');
        }
        return $ev;
    }

    /**
     * Alle Termine, die den Zeitraum berühren (Ortszeit-Grenzen), sortiert.
     * @return list<array<string, mixed>>
     */
    public static function between(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $utc = new DateTimeZone('UTC');
        return Db::all(
            'SELECT e.id, e.feed_id, e.title, e.location, e.starts_at, e.ends_at, e.all_day, e.customer_id, e.inquiry_id,
                    f.name AS feed_name, f.color AS feed_color, c.name AS customer_name, i.number AS inquiry_number
             FROM calendar_events e
             LEFT JOIN calendar_feeds f ON f.id = e.feed_id
             LEFT JOIN customers c ON c.id = e.customer_id
             LEFT JOIN inquiries i ON i.id = e.inquiry_id
             WHERE (e.feed_id IS NULL OR f.active = 1) AND e.starts_at < ? AND (e.ends_at > ? OR (e.ends_at = e.starts_at AND e.starts_at >= ?))
             ORDER BY e.all_day DESC, e.starts_at, e.title',
            [$to->setTimezone($utc)->format('Y-m-d H:i:s'), $from->setTimezone($utc)->format('Y-m-d H:i:s'), $from->setTimezone($utc)->format('Y-m-d H:i:s')]
        );
    }

    /** @return list<array<string, mixed>> */
    public static function forInquiry(int $inquiryId): array
    {
        return Db::all('SELECT id, title, starts_at, ends_at, all_day FROM calendar_events WHERE inquiry_id = ? ORDER BY starts_at', [$inquiryId]);
    }

    /** @return list<array<string, mixed>> */
    public static function forCustomer(int $customerId): array
    {
        return Db::all('SELECT id, title, starts_at, ends_at, all_day FROM calendar_events WHERE customer_id = ? ORDER BY starts_at DESC LIMIT 20', [$customerId]);
    }

    // ---------------------------------------------------------------- Abos (Outlook, Google, ICS)

    public static function addFeed(string $name, string $url, string $provider, string $color): int
    {
        $name = trim($name);
        $url = self::normalizeUrl($url);
        if ($name === '') {
            throw new CalendarException('Bitte einen Namen angeben.');
        }
        if (!isset(self::PROVIDERS[$provider])) {
            $provider = 'ics';
        }
        if (!preg_match('/^#[0-9a-f]{6}$/i', $color)) {
            $color = '#1b6ca8';
        }
        $id = Db::insert('calendar_feeds', [
            'name' => mb_substr($name, 0, 120),
            'provider' => $provider,
            'url_enc' => Secret::encrypt($url),
            'color' => strtolower($color),
            'active' => 1,
            'created_at' => Db::now(),
        ]);
        Audit::log('kalender_abo_angelegt', 'calendar_feed', $id, $name);
        return $id;
    }

    public static function deleteFeed(int $id): void
    {
        $f = self::feed($id);
        Db::run('DELETE FROM calendar_feeds WHERE id = ?', [$id]);
        Audit::log('kalender_abo_geloescht', 'calendar_feed', $id, (string) $f['name']);
    }

    public static function toggleFeed(int $id): void
    {
        self::feed($id);
        Db::run('UPDATE calendar_feeds SET active = 1 - active WHERE id = ?', [$id]);
    }

    /** @return array<string, mixed> */
    public static function feed(int $id): array
    {
        $f = Db::one('SELECT * FROM calendar_feeds WHERE id = ?', [$id]);
        if ($f === null) {
            throw new CalendarException('Kalender nicht gefunden.');
        }
        return $f;
    }

    /** @return list<array<string, mixed>> */
    public static function feeds(): array
    {
        return Db::all('SELECT * FROM calendar_feeds ORDER BY name');
    }

    public static function normalizeUrl(string $url): string
    {
        $url = trim($url);
        if (str_starts_with(strtolower($url), 'webcal://')) {
            $url = 'https://' . substr($url, 9);
        }
        if (!preg_match('#^https?://[^\s/]+#i', $url) || !filter_var($url, FILTER_VALIDATE_URL)) {
            throw new CalendarException('Bitte die ICS-Adresse des Kalenders einfügen (beginnt mit https:// oder webcal://).');
        }
        return $url;
    }

    /** Kalender abrufen und Termine neu schreiben. Gibt die Anzahl der Termine zurück. */
    public static function sync(int $id): int
    {
        $feed = self::feed($id);
        try {
            $ics = self::download(Secret::decrypt((string) $feed['url_enc']));
            if (!str_contains($ics, 'BEGIN:VCALENDAR')) {
                throw new CalendarException('Unter der Adresse liegt kein Kalender (ICS). Bitte die Adresse prüfen.');
            }
            $tz = self::tz();
            $now = new DateTimeImmutable('now', $tz);
            $events = (new IcsParser($tz))->events($ics, $now->modify('-' . self::PAST_DAYS . ' days')->setTime(0, 0), $now->modify('+' . self::FUTURE_DAYS . ' days'));
        } catch (\Throwable $e) {
            $msg = $e instanceof CalendarException ? $e->getMessage() : 'Abruf fehlgeschlagen: ' . $e->getMessage();
            Db::run('UPDATE calendar_feeds SET last_sync_at = ?, last_error = ? WHERE id = ?', [Db::now(), mb_substr($msg, 0, 255), $id]);
            throw new CalendarException($msg);
        }
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            Db::run('DELETE FROM calendar_events WHERE feed_id = ?', [$id]);
            $now = Db::now();
            $stmt = $pdo->prepare('INSERT INTO calendar_events (feed_id, uid, title, location, description, starts_at, ends_at, all_day, created_at, updated_at)
                                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($events as $ev) {
                $stmt->execute([
                    $id,
                    mb_substr($ev['uid'], 0, 255),
                    mb_substr($ev['title'], 0, 255),
                    mb_substr($ev['location'], 0, 255) ?: null,
                    mb_substr($ev['description'], 0, 20000) ?: null,
                    $ev['start']->format('Y-m-d H:i:s'),
                    $ev['end']->format('Y-m-d H:i:s'),
                    $ev['all_day'] ? 1 : 0,
                    $now,
                    $now,
                ]);
            }
            Db::run('UPDATE calendar_feeds SET last_sync_at = ?, last_error = NULL, event_count = ? WHERE id = ?', [$now, count($events), $id]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return count($events);
    }

    /** Alle aktiven Abos abgleichen, deren letzter Abruf länger als SYNC_MINUTES her ist. @return array{synced: int, errors: list<string>} */
    public static function syncDue(bool $force = false): array
    {
        $result = ['synced' => 0, 'errors' => []];
        $limit = gmdate('Y-m-d H:i:s', time() - self::SYNC_MINUTES * 60);
        $feeds = $force
            ? Db::all('SELECT id, name FROM calendar_feeds WHERE active = 1')
            : Db::all('SELECT id, name FROM calendar_feeds WHERE active = 1 AND (last_sync_at IS NULL OR last_sync_at < ?)', [$limit]);
        foreach ($feeds as $f) {
            try {
                self::sync((int) $f['id']);
                $result['synced']++;
            } catch (\Throwable $e) {
                $result['errors'][] = $f['name'] . ': ' . $e->getMessage();
            }
        }
        return $result;
    }

    private static function download(string $url): string
    {
        if (self::$fetcher !== null) {
            return (self::$fetcher)($url);
        }
        $host = (string) parse_url($url, PHP_URL_HOST);
        $ip = gethostbyname($host);
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            throw new CalendarException('Die Kalender-Adresse ist aus dem Internet nicht erreichbar.');
        }
        $ctx = stream_context_create([
            'http' => [
                'timeout' => 20,
                'follow_location' => 1,
                'max_redirects' => 5,
                'header' => "User-Agent: WEITBLICK-Admincenter/" . AC_VERSION . "\r\nAccept: text/calendar, */*\r\n",
                'ignore_errors' => true,
            ],
        ]);
        $fh = @fopen($url, 'rb', false, $ctx);
        if ($fh === false) {
            throw new CalendarException('Der Kalender konnte nicht abgerufen werden. Ist die Adresse noch gültig?');
        }
        $meta = stream_get_meta_data($fh);
        $status = 0;
        foreach ($meta['wrapper_data'] ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $h, $m)) {
                $status = (int) $m[1];
            }
        }
        $body = stream_get_contents($fh, self::MAX_BYTES + 1);
        fclose($fh);
        if ($status >= 400) {
            throw new CalendarException("Der Kalender-Server antwortet mit Fehler $status. Ist die Adresse noch freigegeben?");
        }
        if ($body === false || strlen($body) > self::MAX_BYTES) {
            throw new CalendarException('Der Kalender ist zu groß oder leer.');
        }
        return $body;
    }

    // ---------------------------------------------------------------- Export für Outlook/Google

    /** Eigene Termine als ICS, zum Abonnieren in Outlook, Google oder am Handy. */
    public static function exportIcs(): string
    {
        $utc = new DateTimeZone('UTC');
        $tz = self::tz();
        $rows = Db::all('SELECT * FROM calendar_events WHERE feed_id IS NULL AND ends_at >= ? ORDER BY starts_at', [gmdate('Y-m-d H:i:s', time() - 90 * 86400)]);
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//WEITBLICK//Admincenter ' . AC_VERSION . '//DE', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH', 'X-WR-CALNAME:WEITBLICK Admincenter'];
        foreach ($rows as $r) {
            $start = new DateTimeImmutable((string) $r['starts_at'], $utc);
            $end = new DateTimeImmutable((string) $r['ends_at'], $utc);
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:' . ($r['uid'] ?: $r['id'] . '@admincenter');
            $lines[] = 'DTSTAMP:' . (new DateTimeImmutable((string) $r['updated_at'], $utc))->format('Ymd\THis\Z');
            if ((int) $r['all_day'] === 1) {
                $lines[] = 'DTSTART;VALUE=DATE:' . $start->setTimezone($tz)->format('Ymd');
                $lines[] = 'DTEND;VALUE=DATE:' . $end->setTimezone($tz)->format('Ymd');
            } else {
                $lines[] = 'DTSTART:' . $start->format('Ymd\THis\Z');
                $lines[] = 'DTEND:' . $end->format('Ymd\THis\Z');
            }
            $lines[] = 'SUMMARY:' . self::icsText((string) $r['title']);
            if ($r['location']) {
                $lines[] = 'LOCATION:' . self::icsText((string) $r['location']);
            }
            if ($r['description']) {
                $lines[] = 'DESCRIPTION:' . self::icsText((string) $r['description']);
            }
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';
        return implode("\r\n", array_map([self::class, 'fold'], $lines)) . "\r\n";
    }

    public static function exportToken(): string
    {
        $t = Settings::get('calendar.export_token');
        if ($t === '') {
            $t = bin2hex(random_bytes(16));
            Settings::set('calendar.export_token', $t);
        }
        return $t;
    }

    private static function icsText(string $s): string
    {
        return strtr(str_replace("\r\n", "\n", $s), ['\\' => '\\\\', ';' => '\\;', ',' => '\\,', "\n" => '\\n', "\r" => '']);
    }

    /** Zeilen auf 75 Bytes falten, ohne UTF-8-Zeichen zu zerschneiden. */
    private static function fold(string $line): string
    {
        $out = '';
        $cur = '';
        foreach (mb_str_split($line) as $ch) {
            if (strlen($cur) + strlen($ch) > 75) {
                $out .= $cur . "\r\n ";
                $cur = '';
            }
            $cur .= $ch;
        }
        return $out . $cur;
    }

    private static function time(DateTimeImmutable $date, string $hm): ?DateTimeImmutable
    {
        if (!preg_match('/^(\d{1,2})[:.](\d{2})$/', trim($hm), $m) || (int) $m[1] > 23 || (int) $m[2] > 59) {
            return null;
        }
        return $date->setTime((int) $m[1], (int) $m[2]);
    }
}

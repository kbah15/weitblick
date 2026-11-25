<?php
declare(strict_types=1);

namespace Admincenter\Jarvis;

use Admincenter\Calendar\CalendarService;
use Admincenter\Core\Db;
use Admincenter\Modules\Calendar\CalendarModule;
use Admincenter\Tickets\TicketService;
use DateTimeImmutable;

/**
 * Tagesbriefing aus den echten Daten des Admincenters: Termine, Anfragen, Angebote, Aufträge, Lizenzen
 * und offene Vorschläge von JARVIS. Keine KI, keine Schätzungen – nur was in der Datenbank steht.
 */
final class Briefing
{
    /**
     * @return array{date: string, summary: string, count: int, sections: list<array{key: string, title: string, items: list<array{text: string, detail: string, path: string, level: string}>}>}
     */
    public static function build(?DateTimeImmutable $now = null, bool $forJarvis = false): array
    {
        $tz = CalendarService::tz();
        $now = ($now ?? new DateTimeImmutable('now', $tz))->setTimezone($tz);
        $today = $now->setTime(0, 0);
        $d = static fn (?string $date): string => $date ? date('d.m.', (int) strtotime($date)) : '';
        $todayStr = $today->format('Y-m-d');
        $sections = [];
        $summary = [];

        // Termine heute
        $items = [];
        $days = CalendarModule::byDay(CalendarService::between($today, $today->modify('+1 day')), $today, $today->modify('+1 day'));
        foreach ($days[$todayStr] ?? [] as $e) {
            $time = $e['time'] ? $e['time'] . '–' . $e['time_end'] : 'ganztägig';
            $items[] = ['text' => $time . ' ' . $e['title'], 'detail' => (string) ($e['location'] ?? ''), 'path' => '/kalender/' . $e['id'], 'level' => 'info'];
        }
        if ($items) {
            $summary[] = self::n(count($items), 'Termin', 'Termine');
        }
        $sections[] = ['key' => 'termine', 'title' => 'Termine heute', 'items' => $items];

        // Anfragen: neu oder seit mehr als 2 Tagen offen
        $items = [];
        $rows = Db::all(
            "SELECT id, number, subject, name, company, status, received_at FROM inquiries
             WHERE status = 'new' OR (status = 'open' AND received_at < ?)
             ORDER BY FIELD(status, 'new') DESC, received_at LIMIT 20",
            [gmdate('Y-m-d H:i:s', $now->getTimestamp() - 2 * 86400)]
        );
        $new = 0;
        foreach ($rows as $r) {
            $who = trim((string) ($r['company'] ?: $r['name']));
            $days = max(0, (int) floor(($now->getTimestamp() - strtotime($r['received_at'] . ' UTC')) / 86400));
            if ($r['status'] === 'new') {
                $new++;
                $detail = 'neu' . ($days > 0 ? ', seit ' . self::n($days, 'Tag', 'Tagen') : '');
            } else {
                $detail = 'seit ' . self::n($days, 'Tag', 'Tagen') . ' offen';
            }
            $items[] = ['text' => $r['number'] . ' · ' . $r['subject'] . ($who !== '' ? ' (' . $who . ')' : ''), 'detail' => $detail, 'path' => '/anfragen/' . $r['id'], 'level' => $days >= 3 ? 'warn' : 'info'];
        }
        if ($new) {
            $summary[] = self::n($new, 'neue Anfrage', 'neue Anfragen');
        }
        if (count($items) > $new) {
            $summary[] = self::n(count($items) - $new, 'Anfrage wartet', 'Anfragen warten') . ' auf Antwort';
        }
        $sections[] = ['key' => 'anfragen', 'title' => 'Anfragen', 'items' => $items];

        // Tickets aus allen Systemen: dringend/hoch offen, neu, oder seit mehr als 2 Tagen ohne Bewegung
        $items = [];
        $urgent = 0;
        $rows = Db::all(
            "SELECT t.id, t.number, t.title, t.status, t.priority, t.created_at, t.updated_at, s.name AS system_name
             FROM tickets t LEFT JOIN ticket_systems s ON s.id = t.system_id
             WHERE t.status IN ('new', 'open') AND (t.priority IN ('urgent', 'high') OR t.status = 'new' OR t.updated_at < ?)"
            . ($forJarvis ? ' AND (t.system_id IS NULL OR s.jarvis_visible = 1)' : '') . "
             ORDER BY FIELD(t.priority, 'urgent', 'high', 'normal', 'low'), t.created_at LIMIT 20",
            [gmdate('Y-m-d H:i:s', $now->getTimestamp() - 2 * 86400)]
        );
        foreach ($rows as $r) {
            $days = max(0, (int) floor(($now->getTimestamp() - strtotime($r['created_at'] . ' UTC')) / 86400));
            $hot = in_array($r['priority'], ['urgent', 'high'], true);
            $urgent += $r['priority'] === 'urgent' ? 1 : 0;
            $detail = (TicketService::PRIORITY[$r['priority']] ?? $r['priority']) . ' · ' . ($r['status'] === 'new' ? 'neu' : 'in Bearbeitung')
                . ($days > 0 ? ', seit ' . self::n($days, 'Tag', 'Tagen') : '');
            $items[] = ['text' => $r['number'] . ' · ' . $r['title'] . ' (' . ($r['system_name'] ?: 'manuell') . ')', 'detail' => $detail, 'path' => '/tickets/' . $r['id'], 'level' => $hot || $days >= 3 ? 'warn' : 'info'];
        }
        if ($items) {
            $summary[] = self::n(count($items), 'Ticket', 'Tickets') . ' offen' . ($urgent ? ' (' . $urgent . ' dringend)' : '');
        }
        $sections[] = ['key' => 'tickets', 'title' => 'Tickets', 'items' => $items];

        // Angebote: laufen in 7 Tagen ab oder sind abgelaufen; Entwürfe älter als 2 Tage
        $items = [];
        $exp = 0;
        foreach (Db::all("SELECT id, number, title, valid_until FROM quotes WHERE status = 'sent' AND valid_until IS NOT NULL AND valid_until <= ? ORDER BY valid_until LIMIT 20", [$today->modify('+7 days')->format('Y-m-d')]) as $q) {
            $past = $q['valid_until'] < $todayStr;
            $exp++;
            $items[] = ['text' => $q['number'] . ' · ' . $q['title'], 'detail' => $past ? 'abgelaufen am ' . $d($q['valid_until']) . ' – nachfassen oder verlängern' : 'gültig bis ' . $d($q['valid_until']) . ' – nachfassen', 'path' => '/angebote/' . $q['id'], 'level' => $past ? 'warn' : 'info'];
        }
        foreach (Db::all("SELECT id, number, title FROM quotes WHERE status = 'draft' AND created_at < ? ORDER BY id LIMIT 10", [gmdate('Y-m-d H:i:s', $now->getTimestamp() - 2 * 86400)]) as $q) {
            $items[] = ['text' => $q['number'] . ' · ' . $q['title'], 'detail' => 'Entwurf, noch nicht gesendet', 'path' => '/angebote/' . $q['id'], 'level' => 'info'];
        }
        if ($exp) {
            $summary[] = self::n($exp, 'Angebot läuft', 'Angebote laufen') . ' ab';
        }
        $sections[] = ['key' => 'angebote', 'title' => 'Angebote', 'items' => $items];

        // Aufträge: fällig in 7 Tagen oder überfällig
        $items = [];
        $late = 0;
        foreach (Db::all("SELECT o.id, o.number, o.title, o.due_date, c.name AS customer FROM orders o LEFT JOIN customers c ON c.id = o.customer_id WHERE o.status IN ('open', 'in_progress') AND o.due_date IS NOT NULL AND o.due_date <= ? ORDER BY o.due_date LIMIT 20", [$today->modify('+7 days')->format('Y-m-d')]) as $o) {
            $past = $o['due_date'] < $todayStr;
            $late += $past ? 1 : 0;
            $items[] = ['text' => $o['number'] . ' · ' . $o['title'] . ($o['customer'] ? ' (' . $o['customer'] . ')' : ''), 'detail' => ($past ? 'überfällig seit ' : 'fällig am ') . $d($o['due_date']), 'path' => '/auftraege/' . $o['id'], 'level' => $past ? 'warn' : 'info'];
        }
        if ($items) {
            $summary[] = self::n(count($items), 'Auftrag', 'Aufträge') . ' bald fällig' . ($late ? ' (' . $late . ' überfällig)' : '');
        }
        $sections[] = ['key' => 'auftraege', 'title' => 'Aufträge', 'items' => $items];

        // Lizenzen
        $items = [];
        foreach (Db::all(
            "SELECT p.id, p.seats, p.valid_until, c.name AS customer, pr.name AS product FROM license_packages p
             JOIN customers c ON c.id = p.customer_id JOIN products pr ON pr.id = p.product_id
             WHERE p.status = 'active' AND p.valid_until IS NOT NULL AND p.valid_until <= ? ORDER BY p.valid_until LIMIT 20",
            [$today->modify('+30 days')->format('Y-m-d')]
        ) as $p) {
            $past = $p['valid_until'] < $todayStr;
            $items[] = ['text' => $p['product'] . ' · ' . $p['seats'] . ' Lizenzen · ' . $p['customer'], 'detail' => ($past ? 'abgelaufen am ' : 'läuft ab am ') . $d($p['valid_until']) . ' – verlängern?', 'path' => '/lizenzen/' . $p['id'], 'level' => $past ? 'warn' : 'info'];
        }
        $unsent = (int) Db::value("SELECT COUNT(*) FROM licenses WHERE status = 'active' AND sent_at IS NULL");
        if ($unsent) {
            $items[] = ['text' => self::n($unsent, 'Lizenz', 'Lizenzen') . ' noch nicht versendet', 'detail' => 'Schlüssel an die E-Mail-Adressen schicken', 'path' => '/lizenzen', 'level' => 'warn'];
        }
        if ($items) {
            $summary[] = self::n(count($items), 'Hinweis', 'Hinweise') . ' zu Lizenzen';
        }
        $sections[] = ['key' => 'lizenzen', 'title' => 'Lizenzen', 'items' => $items];

        // Vorschläge von JARVIS
        $items = [];
        foreach (Db::all("SELECT id, title, kind FROM jarvis_suggestions WHERE status = 'open' ORDER BY id DESC LIMIT 20") as $s) {
            $items[] = ['text' => $s['title'], 'detail' => JarvisService::KINDS[$s['kind']] ?? '', 'path' => '/jarvis#vorschlag-' . $s['id'], 'level' => 'info'];
        }
        if ($items) {
            $summary[] = self::n(count($items), 'Vorschlag', 'Vorschläge') . ' von JARVIS';
        }
        $sections[] = ['key' => 'vorschlaege', 'title' => 'Vorschläge von JARVIS', 'items' => $items];

        $count = array_sum(array_map(static fn (array $s): int => count($s['items']), $sections));
        return [
            'date' => $todayStr,
            'summary' => $summary ? 'Heute: ' . implode(', ', $summary) . '.' : 'Heute steht nichts Dringendes an.',
            'count' => $count,
            'sections' => $sections,
        ];
    }

    /** Briefing als Text für die E-Mail. @param array<string, mixed> $b */
    public static function text(array $b): string
    {
        $out = [];
        foreach ($b['sections'] as $s) {
            if (!$s['items']) {
                continue;
            }
            $out[] = '**' . $s['title'] . '**';
            foreach ($s['items'] as $it) {
                $out[] = '• ' . $it['text'] . ($it['detail'] !== '' ? ' – ' . $it['detail'] : '');
            }
            $out[] = '';
        }
        return trim(implode("\n", $out));
    }

    private static function n(int $n, string $one, string $many): string
    {
        return $n . ' ' . ($n === 1 ? $one : $many);
    }
}

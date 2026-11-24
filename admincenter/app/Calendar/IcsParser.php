<?php
declare(strict_types=1);

namespace Admincenter\Calendar;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Liest iCalendar-Dateien (RFC 5545), wie sie Outlook/Microsoft 365 („Kalender veröffentlichen“)
 * und Google Kalender („Privatadresse im iCal-Format“) liefern, und rechnet Serientermine
 * für einen Zeitraum aus. Unterstützt: DTSTART/DTEND/DURATION, ganztägig, TZID (auch Windows-Namen),
 * RRULE mit FREQ, INTERVAL, COUNT, UNTIL, BYDAY, BYMONTHDAY, BYMONTH, BYSETPOS, außerdem EXDATE,
 * geänderte Einzeltermine (RECURRENCE-ID) und abgesagte Termine.
 */
final class IcsParser
{
    /** Windows-Zeitzonen aus Outlook → IANA */
    private const WINDOWS_TZ = [
        'w. europe standard time' => 'Europe/Berlin',
        'central europe standard time' => 'Europe/Budapest',
        'central european standard time' => 'Europe/Warsaw',
        'romance standard time' => 'Europe/Paris',
        'gmt standard time' => 'Europe/London',
        'greenwich standard time' => 'Atlantic/Reykjavik',
        'e. europe standard time' => 'Europe/Chisinau',
        'fle standard time' => 'Europe/Kiev',
        'gtb standard time' => 'Europe/Bucharest',
        'russian standard time' => 'Europe/Moscow',
        'turkey standard time' => 'Europe/Istanbul',
        'eastern standard time' => 'America/New_York',
        'central standard time' => 'America/Chicago',
        'mountain standard time' => 'America/Denver',
        'pacific standard time' => 'America/Los_Angeles',
        'utc' => 'UTC',
        'coordinated universal time' => 'UTC',
    ];

    private const DAYS = ['MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6, 'SU' => 7];
    private const MAX_OCCURRENCES = 3000;

    private DateTimeZone $defaultTz;

    public function __construct(?DateTimeZone $defaultTz = null)
    {
        $this->defaultTz = $defaultTz ?? new DateTimeZone(date_default_timezone_get());
    }

    /**
     * @return list<array{uid: string, title: string, location: string, description: string, start: DateTimeImmutable, end: DateTimeImmutable, all_day: bool}>
     *         Zeiten in UTC, nach Beginn sortiert
     */
    public function events(string $ics, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $masters = [];
        $overrides = [];
        foreach ($this->vevents($ics) as $props) {
            $ev = $this->event($props);
            if ($ev === null) {
                continue;
            }
            if (isset($props['RECURRENCE-ID'])) {
                $rid = $this->date($props['RECURRENCE-ID'][0]);
                if ($rid !== null) {
                    $overrides[$ev['uid']][$rid['dt']->getTimestamp()] = $ev;
                }
                continue;
            }
            $masters[] = $ev;
        }

        $out = [];
        foreach ($masters as $ev) {
            $duration = $ev['end']->getTimestamp() - $ev['start']->getTimestamp();
            $starts = $ev['rrule'] !== null ? $this->expand($ev, $from, $to) : [$ev['start']];
            foreach ($starts as $start) {
                $key = $start->getTimestamp();
                if (isset($ev['exdates'][$key])) {
                    continue;
                }
                $occ = $overrides[$ev['uid']][$key] ?? null;
                if ($occ !== null) {
                    unset($overrides[$ev['uid']][$key]);
                } else {
                    $occ = $ev;
                    $occ['start'] = $start;
                    $occ['end'] = $ev['all_day']
                        ? $start->add(new DateInterval('P' . max(1, (int) round($duration / 86400)) . 'D'))
                        : $start->setTimestamp($start->getTimestamp() + $duration);
                }
                if (!$occ['cancelled']) {
                    $out[] = $occ;
                }
            }
        }
        // Verschobene Einzeltermine, deren ursprünglicher Termin außerhalb lag
        foreach ($overrides as $list) {
            foreach ($list as $occ) {
                if (!$occ['cancelled']) {
                    $out[] = $occ;
                }
            }
        }

        $utc = new DateTimeZone('UTC');
        $result = [];
        foreach ($out as $o) {
            $end = $o['end'] > $o['start'] ? $o['end'] : $o['start'];
            $overlaps = $o['start'] < $to && ($end > $from || ($end == $o['start'] && $o['start'] >= $from));
            if (!$overlaps) {
                continue;
            }
            $result[] = [
                'uid' => $o['uid'],
                'title' => $o['title'],
                'location' => $o['location'],
                'description' => $o['description'],
                'start' => $o['start']->setTimezone($utc),
                'end' => $end->setTimezone($utc),
                'all_day' => $o['all_day'],
            ];
        }
        usort($result, static fn ($a, $b) => $a['start'] <=> $b['start']);
        return $result;
    }

    /** @return list<array<string, list<array{value: string, params: array<string, string>}>>> */
    private function vevents(string $ics): array
    {
        $ics = str_replace(["\r\n", "\r"], "\n", $ics);
        $ics = preg_replace("/\n[ \t]/", '', $ics) ?? $ics; // Zeilen entfalten
        $events = [];
        $current = null;
        $depth = 0;
        foreach (explode("\n", $ics) as $line) {
            if ($line === '') {
                continue;
            }
            $upper = strtoupper($line);
            if ($upper === 'BEGIN:VEVENT') {
                $current = [];
                $depth = 0;
                continue;
            }
            if ($current === null) {
                continue;
            }
            if ($upper === 'END:VEVENT') {
                $events[] = $current;
                $current = null;
                continue;
            }
            if (str_starts_with($upper, 'BEGIN:')) {
                $depth++; // z. B. VALARM
                continue;
            }
            if (str_starts_with($upper, 'END:')) {
                $depth = max(0, $depth - 1);
                continue;
            }
            if ($depth > 0) {
                continue;
            }
            $prop = $this->property($line);
            if ($prop !== null) {
                $current[$prop[0]][] = ['value' => $prop[1], 'params' => $prop[2]];
            }
        }
        return $events;
    }

    /** @return array{0: string, 1: string, 2: array<string, string>}|null */
    private function property(string $line): ?array
    {
        $inQuote = false;
        $len = strlen($line);
        for ($i = 0; $i < $len; $i++) {
            $c = $line[$i];
            if ($c === '"') {
                $inQuote = !$inQuote;
            } elseif ($c === ':' && !$inQuote) {
                break;
            }
        }
        if ($i >= $len) {
            return null;
        }
        $head = substr($line, 0, $i);
        $value = substr($line, $i + 1);
        $parts = explode(';', $head);
        $name = strtoupper(trim((string) array_shift($parts)));
        $params = [];
        foreach ($parts as $p) {
            $eq = strpos($p, '=');
            if ($eq !== false) {
                $params[strtoupper(substr($p, 0, $eq))] = trim(substr($p, $eq + 1), '"');
            }
        }
        return [$name, $value, $params];
    }

    /** @param array<string, list<array{value: string, params: array<string, string>}>> $p */
    private function event(array $p): ?array
    {
        if (!isset($p['DTSTART'])) {
            return null;
        }
        $start = $this->date($p['DTSTART'][0]);
        if ($start === null) {
            return null;
        }
        $allDay = $start['date'];
        $end = isset($p['DTEND']) ? $this->date($p['DTEND'][0]) : null;
        if ($end !== null) {
            $endDt = $end['dt'];
        } elseif (isset($p['DURATION'])) {
            $endDt = $this->addDuration($start['dt'], $p['DURATION'][0]['value']);
        } else {
            $endDt = $allDay ? $start['dt']->add(new DateInterval('P1D')) : $start['dt'];
        }
        $exdates = [];
        foreach ($p['EXDATE'] ?? [] as $ex) {
            foreach (explode(',', $ex['value']) as $v) {
                $d = $this->date(['value' => trim($v), 'params' => $ex['params']], $start['dt']->getTimezone());
                if ($d !== null) {
                    $exdates[$d['dt']->getTimestamp()] = true;
                }
            }
        }
        $rrule = null;
        if (isset($p['RRULE'])) {
            $rrule = [];
            foreach (explode(';', $p['RRULE'][0]['value']) as $part) {
                [$k, $v] = array_pad(explode('=', $part, 2), 2, '');
                $rrule[strtoupper($k)] = strtoupper($v);
            }
        }
        $text = fn (string $k): string => isset($p[$k]) ? self::unescape($p[$k][0]['value']) : '';
        $uid = $text('UID');
        return [
            'uid' => $uid !== '' ? $uid : 'nouid-' . sha1(serialize($p['DTSTART']) . $text('SUMMARY')),
            'title' => $text('SUMMARY') !== '' ? $text('SUMMARY') : '(ohne Titel)',
            'location' => $text('LOCATION'),
            'description' => $text('DESCRIPTION'),
            'start' => $start['dt'],
            'end' => $endDt,
            'all_day' => $allDay,
            'rrule' => $rrule,
            'exdates' => $exdates,
            'cancelled' => strtoupper($text('STATUS')) === 'CANCELLED',
        ];
    }

    /**
     * @param array{value: string, params: array<string, string>} $prop
     * @return array{dt: DateTimeImmutable, date: bool}|null
     */
    private function date(array $prop, ?DateTimeZone $fallbackTz = null): ?array
    {
        $v = trim($prop['value']);
        $isDate = strtoupper($prop['params']['VALUE'] ?? '') === 'DATE' || preg_match('/^\d{8}$/', $v);
        if ($isDate) {
            $d = DateTimeImmutable::createFromFormat('!Ymd', substr($v, 0, 8), $this->defaultTz);
            return $d ? ['dt' => $d, 'date' => true] : null;
        }
        if (!preg_match('/^(\d{8}T\d{6})(Z?)$/i', $v, $m)) {
            return null;
        }
        $tz = $m[2] !== '' ? new DateTimeZone('UTC') : $this->tz($prop['params']['TZID'] ?? null, $fallbackTz);
        $d = DateTimeImmutable::createFromFormat('Ymd\THis', strtoupper($m[1]), $tz);
        return $d ? ['dt' => $d, 'date' => false] : null;
    }

    private function tz(?string $tzid, ?DateTimeZone $fallback): DateTimeZone
    {
        if ($tzid === null || $tzid === '') {
            return $fallback ?? $this->defaultTz;
        }
        $tzid = trim($tzid, '"/ ');
        $mapped = self::WINDOWS_TZ[strtolower($tzid)] ?? $tzid;
        try {
            return new DateTimeZone($mapped);
        } catch (\Exception) {
            // unbekannter Name, z. B. "(UTC+01:00) Amsterdam, Berlin, …" aus älteren Outlook-Versionen
            return $this->defaultTz;
        }
    }

    private function addDuration(DateTimeImmutable $dt, string $duration): DateTimeImmutable
    {
        $neg = str_starts_with($duration, '-');
        $duration = ltrim($duration, '+-');
        try {
            $iv = new DateInterval($duration);
        } catch (\Exception) {
            return $dt;
        }
        return $neg ? $dt->sub($iv) : $dt->add($iv);
    }

    private static function unescape(string $s): string
    {
        return trim(strtr($s, ['\\n' => "\n", '\\N' => "\n", '\\,' => ',', '\\;' => ';', '\\\\' => '\\']));
    }

    /**
     * Beginnzeiten einer Serie bis $to (in der Zeitzone des Serienbeginns, damit Sommerzeit stimmt).
     * @param array<string, mixed> $ev
     * @return list<DateTimeImmutable>
     */
    private function expand(array $ev, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        /** @var DateTimeImmutable $start */
        $start = $ev['start'];
        $r = $ev['rrule'];
        $freq = $r['FREQ'] ?? '';
        $interval = max(1, (int) ($r['INTERVAL'] ?? 1));
        $count = isset($r['COUNT']) ? (int) $r['COUNT'] : null;
        $until = null;
        if (isset($r['UNTIL'])) {
            $u = $this->date(['value' => $r['UNTIL'], 'params' => []], $start->getTimezone());
            $until = $u ? ($u['date'] ? $u['dt']->setTime(23, 59, 59) : $u['dt']) : null;
        }
        $byDay = [];
        foreach (array_filter(explode(',', $r['BYDAY'] ?? '')) as $d) {
            if (preg_match('/^([+-]?\d{1,2})?(MO|TU|WE|TH|FR|SA|SU)$/', $d, $m)) {
                $byDay[] = [(int) ($m[1] ?? 0), self::DAYS[$m[2]]];
            }
        }
        $byMonthDay = array_map('intval', array_filter(explode(',', $r['BYMONTHDAY'] ?? ''), 'strlen'));
        $byMonth = array_map('intval', array_filter(explode(',', $r['BYMONTH'] ?? ''), 'strlen'));
        $bySetPos = array_map('intval', array_filter(explode(',', $r['BYSETPOS'] ?? ''), 'strlen'));
        $h = (int) $start->format('H');
        $i = (int) $start->format('i');
        $s = (int) $start->format('s');

        $keepFrom = $from->modify('-31 days'); // lange Termine, die vor dem Zeitraum beginnen
        $out = [];
        $emitted = 0;
        for ($n = 0; $n < 20000; $n++) {
            $candidates = [];
            switch ($freq) {
                case 'DAILY':
                    $candidates[] = $start->modify('+' . ($n * $interval) . ' days');
                    break;
                case 'WEEKLY':
                    $weekStart = $start->modify('-' . ((int) $start->format('N') - 1) . ' days')->modify('+' . ($n * $interval) . ' weeks');
                    $days = $byDay ? array_column($byDay, 1) : [(int) $start->format('N')];
                    sort($days);
                    foreach (array_unique($days) as $wd) {
                        $candidates[] = $weekStart->modify('+' . ($wd - 1) . ' days')->setTime($h, $i, $s);
                    }
                    break;
                case 'MONTHLY':
                    $month = $start->modify('first day of this month')->modify('+' . ($n * $interval) . ' months');
                    $candidates = $this->inMonth($month, $byDay, $byMonthDay, (int) $start->format('j'), $h, $i, $s);
                    break;
                case 'YEARLY':
                    $year = (int) $start->format('Y') + $n * $interval;
                    $months = $byMonth ?: [(int) $start->format('n')];
                    foreach ($months as $mo) {
                        $month = $start->setDate($year, $mo, 1);
                        $candidates = array_merge($candidates, $this->inMonth($month, $byDay, $byMonthDay, (int) $start->format('j'), $h, $i, $s));
                    }
                    break;
                default:
                    return [$start];
            }
            usort($candidates, static fn ($a, $b) => $a <=> $b);
            if ($bySetPos && $candidates) {
                $picked = [];
                foreach ($bySetPos as $pos) {
                    $idx = $pos > 0 ? $pos - 1 : count($candidates) + $pos;
                    if (isset($candidates[$idx])) {
                        $picked[] = $candidates[$idx];
                    }
                }
                $candidates = $picked;
            }
            if ($byMonth && $freq !== 'YEARLY') {
                $candidates = array_values(array_filter($candidates, static fn ($c) => in_array((int) $c->format('n'), $byMonth, true)));
            }
            foreach ($candidates as $c) {
                if ($c < $start) {
                    continue;
                }
                if (($until !== null && $c > $until) || ($count !== null && $emitted >= $count) || $c > $to) {
                    return $out;
                }
                $emitted++;
                if ($c < $keepFrom) {
                    continue;
                }
                $out[] = $c;
                if (count($out) >= self::MAX_OCCURRENCES) {
                    return $out;
                }
            }
        }
        return $out;
    }

    /**
     * Termine innerhalb eines Monats nach BYDAY/BYMONTHDAY.
     * @param list<array{0: int, 1: int}> $byDay
     * @param list<int> $byMonthDay
     * @return list<DateTimeImmutable>
     */
    private function inMonth(DateTimeImmutable $month, array $byDay, array $byMonthDay, int $startDay, int $h, int $i, int $s): array
    {
        $first = $month->modify('first day of this month')->setTime($h, $i, $s);
        $days = (int) $first->format('t');
        $out = [];
        if ($byMonthDay) {
            foreach ($byMonthDay as $d) {
                $day = $d > 0 ? $d : $days + $d + 1;
                if ($day >= 1 && $day <= $days) {
                    $out[] = $first->modify('+' . ($day - 1) . ' days');
                }
            }
            if ($byDay) {
                $wds = array_column($byDay, 1);
                $out = array_values(array_filter($out, static fn ($c) => in_array((int) $c->format('N'), $wds, true)));
            }
            return $out;
        }
        if ($byDay) {
            foreach ($byDay as [$ord, $wd]) {
                $matches = [];
                for ($d = 0; $d < $days; $d++) {
                    $c = $first->modify("+$d days");
                    if ((int) $c->format('N') === $wd) {
                        $matches[] = $c;
                    }
                }
                if ($ord === 0) {
                    array_push($out, ...$matches);
                } else {
                    $idx = $ord > 0 ? $ord - 1 : count($matches) + $ord;
                    if (isset($matches[$idx])) {
                        $out[] = $matches[$idx];
                    }
                }
            }
            return $out;
        }
        if ($startDay <= $days) {
            $out[] = $first->modify('+' . ($startDay - 1) . ' days');
        }
        return $out;
    }
}

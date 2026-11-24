<?php
declare(strict_types=1);

namespace Admincenter\Modules\Calendar;

use Admincenter\Calendar\CalendarException;
use Admincenter\Calendar\CalendarService as C;
use Admincenter\Core\Auth;
use Admincenter\Core\Db;
use Admincenter\Core\Http;
use Admincenter\Core\Module;
use Admincenter\Core\Router;
use Admincenter\Core\Session;
use Admincenter\Core\Settings;
use Admincenter\Core\View;
use DateTimeImmutable;
use DateTimeZone;

/** Kalender: eigene Termine und abonnierte Kalender aus Outlook und Google in Wochen- und Monatsansicht. */
final class CalendarModule implements Module
{
    public const WEEKDAYS = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
    public const MONTHS = ['Jänner', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];

    public function menu(): array
    {
        return [['label' => 'Kalender', 'path' => '/kalender', 'order' => 15, 'role' => 'viewer']];
    }

    public function routes(Router $router): void
    {
        $router->get('/kalender', function (): void {
            Auth::require('viewer');
            $sync = ['synced' => 0, 'errors' => []];
            try {
                $sync = C::syncDue();
            } catch (\Throwable $e) {
                error_log((string) $e);
            }
            $tz = C::tz();
            $view = Http::query('ansicht') === 'monat' ? 'monat' : 'woche';
            $day = DateTimeImmutable::createFromFormat('!Y-m-d', Http::query('datum'), $tz) ?: new DateTimeImmutable('today', $tz);
            if ($view === 'monat') {
                $first = $day->modify('first day of this month');
                $from = $first->modify('-' . ((int) $first->format('N') - 1) . ' days');
                $last = $day->modify('last day of this month');
                $to = $last->modify('+' . (8 - (int) $last->format('N')) . ' days');
                $prev = $first->modify('-1 month');
                $next = $first->modify('+1 month');
                $label = self::MONTHS[(int) $day->format('n') - 1] . ' ' . $day->format('Y');
            } else {
                $from = $day->modify('-' . ((int) $day->format('N') - 1) . ' days');
                $to = $from->modify('+7 days');
                $prev = $from->modify('-7 days');
                $next = $from->modify('+7 days');
                $label = 'KW ' . $from->format('W') . ' · ' . $from->format('d.m.') . ' – ' . $to->modify('-1 day')->format('d.m.Y');
            }
            View::render('calendar/index', [
                'view' => $view,
                'day' => $day,
                'label' => $label,
                'prev' => $prev->format('Y-m-d'),
                'next' => $next->format('Y-m-d'),
                'days' => self::byDay(C::between($from, $to), $from, $to),
                'month' => (int) $day->format('n'),
                'today' => (new DateTimeImmutable('today', $tz))->format('Y-m-d'),
                'feeds' => C::feeds(),
                'syncErrors' => $sync['errors'],
            ], 'Kalender');
        });

        $router->get('/kalender/neu', function (): void {
            Auth::require('staff');
            $ev = [
                'title' => '',
                'date' => Http::query('datum') ?: date('Y-m-d'),
                'start' => '09:00',
                'end' => '10:00',
                'all_day' => 0,
                'end_date' => '',
                'location' => '',
                'description' => '',
                'customer_id' => (int) Http::query('kunde') ?: null,
                'inquiry_id' => (int) Http::query('anfrage') ?: null,
            ];
            if ($ev['inquiry_id']) {
                $inq = Db::one('SELECT number, subject, name, company, customer_id FROM inquiries WHERE id = ?', [$ev['inquiry_id']]);
                if ($inq) {
                    $ev['title'] = trim(($inq['company'] ?: $inq['name']) . ': ' . $inq['subject'], ': ');
                    $ev['customer_id'] = $ev['customer_id'] ?: ($inq['customer_id'] ? (int) $inq['customer_id'] : null);
                }
            }
            $this->form(null, $ev, '');
        });

        $router->post('/kalender/neu', function (): void {
            Auth::require('staff');
            $in = $this->input();
            try {
                $id = C::save(null, $in, Auth::id());
            } catch (CalendarException $e) {
                $this->form(null, $in, $e->getMessage());
                return;
            }
            Session::flash('ok', 'Termin angelegt.');
            Http::redirect($this->back($in, $id));
        });

        $router->get('/kalender/{id}', function (int $id): void {
            Auth::require('viewer');
            View::render('calendar/show', ['ev' => $this->load($id)], 'Termin');
        });

        $router->get('/kalender/{id}/bearbeiten', function (int $id): void {
            Auth::require('staff');
            $e = $this->load($id);
            if ($e['feed_id'] !== null) {
                Http::redirect("/kalender/$id");
            }
            $tz = C::tz();
            $utc = new DateTimeZone('UTC');
            $s = (new DateTimeImmutable((string) $e['starts_at'], $utc))->setTimezone($tz);
            $en = (new DateTimeImmutable((string) $e['ends_at'], $utc))->setTimezone($tz);
            $this->form($id, [
                'title' => $e['title'],
                'date' => $s->format('Y-m-d'),
                'start' => $s->format('H:i'),
                'end' => $en->format('H:i'),
                'all_day' => (int) $e['all_day'],
                'end_date' => (int) $e['all_day'] ? $en->modify('-1 day')->format('Y-m-d') : '',
                'location' => $e['location'],
                'description' => $e['description'],
                'customer_id' => $e['customer_id'],
                'inquiry_id' => $e['inquiry_id'],
            ], '');
        });

        $router->post('/kalender/{id}/bearbeiten', function (int $id): void {
            Auth::require('staff');
            $this->load($id);
            $in = $this->input();
            try {
                C::save($id, $in, Auth::id());
            } catch (CalendarException $e) {
                $this->form($id, $in, $e->getMessage());
                return;
            }
            Session::flash('ok', 'Termin gespeichert.');
            Http::redirect("/kalender/$id");
        });

        $router->post('/kalender/{id}/loeschen', function (int $id): void {
            Auth::require('staff');
            $e = $this->load($id);
            try {
                C::delete($id);
                Session::flash('ok', 'Termin gelöscht.');
            } catch (CalendarException $ex) {
                Session::flash('error', $ex->getMessage());
                Http::redirect("/kalender/$id");
            }
            $date = (new DateTimeImmutable((string) $e['starts_at'], new DateTimeZone('UTC')))->setTimezone(C::tz())->format('Y-m-d');
            Http::redirect('/kalender?datum=' . $date);
        });

        // Abos und Export
        $router->get('/kalender/einstellungen', function (): void {
            Auth::require('admin');
            View::render('calendar/settings', [
                'feeds' => C::feeds(),
                'exportUrl' => Http::absoluteUrl('/api/v1/kalender.ics?token=' . C::exportToken()),
            ], 'Kalender · Einstellungen');
        });

        $router->post('/kalender/abo/neu', function (): void {
            Auth::require('admin');
            try {
                $id = C::addFeed(Http::post('name'), Http::post('url'), Http::post('provider'), Http::post('color'));
                try {
                    $n = C::sync($id);
                    Session::flash('ok', "Kalender verbunden, $n Termine übernommen.");
                } catch (CalendarException $e) {
                    Session::flash('warn', 'Kalender gespeichert, aber der Abruf hat nicht geklappt: ' . $e->getMessage());
                }
            } catch (CalendarException $e) {
                Session::flash('error', $e->getMessage());
            }
            Http::redirect('/kalender/einstellungen');
        });

        $router->post('/kalender/abo/{id}/abgleichen', function (int $id): void {
            Auth::require('staff');
            try {
                $n = C::sync($id);
                Session::flash('ok', "Abgeglichen: $n Termine.");
            } catch (CalendarException $e) {
                Session::flash('error', $e->getMessage());
            }
            Http::redirect(Http::post('zurueck') === 'kalender' ? '/kalender' : '/kalender/einstellungen');
        });

        $router->post('/kalender/abo/{id}/umschalten', function (int $id): void {
            Auth::require('admin');
            C::toggleFeed($id);
            Http::redirect('/kalender/einstellungen');
        });

        $router->post('/kalender/abo/{id}/loeschen', function (int $id): void {
            Auth::require('admin');
            C::deleteFeed($id);
            Session::flash('ok', 'Kalender entfernt. In Outlook bzw. Google bleibt alles unverändert.');
            Http::redirect('/kalender/einstellungen');
        });

        $router->post('/kalender/export-neu', function (): void {
            Auth::require('admin');
            Settings::set('calendar.export_token', bin2hex(random_bytes(16)));
            Session::flash('ok', 'Neue Abo-Adresse erzeugt. Die alte funktioniert nicht mehr – in Outlook/Google neu abonnieren.');
            Http::redirect('/kalender/einstellungen');
        });
    }

    /**
     * Termine auf Tage verteilen (mehrtägige an jedem Tag).
     * @param list<array<string, mixed>> $events
     * @return array<string, list<array<string, mixed>>>
     */
    public static function byDay(array $events, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $tz = $from->getTimezone();
        $utc = new DateTimeZone('UTC');
        $days = [];
        for ($d = $from; $d < $to; $d = $d->modify('+1 day')) {
            $days[$d->format('Y-m-d')] = [];
        }
        foreach ($events as $e) {
            $s = (new DateTimeImmutable((string) $e['starts_at'], $utc))->setTimezone($tz);
            $en = (new DateTimeImmutable((string) $e['ends_at'], $utc))->setTimezone($tz);
            $e['time'] = (int) $e['all_day'] ? '' : $s->format('H:i');
            $e['time_end'] = (int) $e['all_day'] ? '' : $en->format('H:i');
            $last = $en > $s ? $en->modify('-1 second') : $s;
            for ($d = $s->setTime(0, 0); $d <= $last; $d = $d->modify('+1 day')) {
                $k = $d->format('Y-m-d');
                if (isset($days[$k])) {
                    $copy = $e;
                    $copy['continued'] = $d->format('Y-m-d') !== $s->format('Y-m-d');
                    $days[$k][] = $copy;
                }
            }
        }
        return $days;
    }

    /** @return array<string, mixed> */
    private function input(): array
    {
        $in = [];
        foreach (['title', 'date', 'start', 'end', 'end_date', 'location', 'customer_id', 'inquiry_id'] as $f) {
            $in[$f] = Http::post($f);
        }
        $in['all_day'] = Http::post('all_day') === '1' ? 1 : 0;
        $in['description'] = (string) ($_POST['description'] ?? '');
        return $in;
    }

    /** @param array<string, mixed> $in */
    private function back(array $in, int $id): string
    {
        return (int) ($in['inquiry_id'] ?? 0) > 0 ? '/anfragen/' . (int) $in['inquiry_id'] : "/kalender/$id";
    }

    /** @param array<string, mixed> $ev */
    private function form(?int $id, array $ev, string $error): void
    {
        View::render('calendar/form', [
            'id' => $id,
            'ev' => $ev,
            'error' => $error,
            'customers' => Db::all('SELECT id, name FROM customers ORDER BY name'),
            'inquiries' => Db::all("SELECT id, number, subject FROM inquiries WHERE status <> 'spam' ORDER BY received_at DESC LIMIT 100"),
        ], $id ? 'Termin bearbeiten' : 'Neuer Termin');
    }

    /** @return array<string, mixed> */
    private function load(int $id): array
    {
        try {
            return C::find($id);
        } catch (CalendarException) {
            http_response_code(404);
            exit('Termin nicht gefunden.');
        }
    }
}

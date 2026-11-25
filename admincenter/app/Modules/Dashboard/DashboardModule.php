<?php
declare(strict_types=1);

namespace Admincenter\Modules\Dashboard;

use Admincenter\Core\Auth;
use Admincenter\Core\Db;
use Admincenter\Core\Module;
use Admincenter\Core\Router;
use Admincenter\Core\View;
use Admincenter\Calendar\CalendarService;
use Admincenter\Inquiries\MailboxFetcher;
use Admincenter\Jarvis\Briefing;
use Admincenter\Jarvis\JarvisService;
use Admincenter\Modules\Calendar\CalendarModule;

/** Startseite: was heute ansteht, mit dem Briefing von JARVIS. */
final class DashboardModule implements Module
{
    public function menu(): array
    {
        return [['label' => 'Cockpit', 'path' => '/', 'order' => 0, 'role' => 'viewer']];
    }

    public function routes(Router $router): void
    {
        $router->get('/', function (): void {
            Auth::require('viewer');
            try {
                MailboxFetcher::runIfDue();
                CalendarService::syncDue();
                JarvisService::sendBriefingIfDue();
            } catch (\Throwable $e) {
                error_log((string) $e);
            }
            $tz = CalendarService::tz();
            $day0 = new \DateTimeImmutable('today', $tz);
            $agenda = CalendarModule::byDay(CalendarService::between($day0, $day0->modify('+2 days')), $day0, $day0->modify('+2 days'));
            $today = date('Y-m-d');
            $in30 = date('Y-m-d', strtotime('+30 days'));
            View::render('dashboard', [
                'counts' => [
                    'customers' => (int) Db::value('SELECT COUNT(*) FROM customers'),
                    'packages' => (int) Db::value("SELECT COUNT(*) FROM license_packages WHERE status = 'active'"),
                    'licenses' => (int) Db::value("SELECT COUNT(*) FROM licenses WHERE status = 'active'"),
                    'activations' => (int) Db::value('SELECT COUNT(*) FROM activations'),
                ],
                'expiring' => Db::all(
                    "SELECT p.*, c.name AS customer_name, pr.name AS product_name
                     FROM license_packages p JOIN customers c ON c.id = p.customer_id JOIN products pr ON pr.id = p.product_id
                     WHERE p.status = 'active' AND p.valid_until IS NOT NULL AND p.valid_until BETWEEN ? AND ?
                     ORDER BY p.valid_until",
                    [$today, $in30]
                ),
                'agenda' => $agenda,
                'briefing' => Briefing::build(),
                'jarvisOpen' => (int) Db::value("SELECT COUNT(*) FROM jarvis_suggestions WHERE status = 'open'"),
                'quotesOpen' => Db::one("SELECT COUNT(*) AS n, COALESCE(SUM(net_total), 0) AS net FROM quotes WHERE status = 'sent'"),
                'quotesExpiring' => Db::all("SELECT id, number, title, valid_until, gross_total FROM quotes WHERE status = 'sent' AND valid_until IS NOT NULL AND valid_until <= ? ORDER BY valid_until LIMIT 8", [date('Y-m-d', strtotime('+7 days'))]),
                'ordersCount' => (int) Db::value("SELECT COUNT(*) FROM orders WHERE status IN ('open', 'in_progress')"),
                'orders' => Db::all("SELECT o.id, o.number, o.title, o.status, o.due_date, c.name AS customer_name FROM orders o LEFT JOIN customers c ON c.id = o.customer_id WHERE o.status IN ('open', 'in_progress') ORDER BY o.due_date IS NULL, o.due_date, o.id LIMIT 8"),
                'inquiries' => Db::all(
                    "SELECT id, number, name, email, company, subject, status, received_at FROM inquiries
                     WHERE status IN ('new', 'open') ORDER BY FIELD(status, 'new') DESC, received_at DESC LIMIT 8"
                ),
                'newInquiries' => (int) Db::value("SELECT COUNT(*) FROM inquiries WHERE status = 'new'"),
                'ticketsOpen' => (int) Db::value("SELECT COUNT(*) FROM tickets WHERE status IN ('new', 'open', 'waiting')"),
                'ticketsUrgent' => (int) Db::value("SELECT COUNT(*) FROM tickets WHERE status IN ('new', 'open', 'waiting') AND priority = 'urgent'"),
                'tickets' => Db::all(
                    "SELECT t.id, t.number, t.title, t.status, t.priority, t.created_at, s.name AS system_name, s.color AS system_color
                     FROM tickets t LEFT JOIN ticket_systems s ON s.id = t.system_id
                     WHERE t.status IN ('new', 'open') ORDER BY FIELD(t.priority, 'urgent', 'high', 'normal', 'low'), FIELD(t.status, 'new') DESC, t.created_at DESC LIMIT 8"
                ),
                'unsent' => (int) Db::value("SELECT COUNT(*) FROM licenses WHERE status = 'active' AND sent_at IS NULL"),
                'recent' => Db::all(
                    'SELECT a.*, u.name AS user_name FROM audit_log a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.id DESC LIMIT 10'
                ),
            ], 'Cockpit');
        });
    }
}

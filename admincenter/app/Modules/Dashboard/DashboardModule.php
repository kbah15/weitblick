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
use Admincenter\Modules\Calendar\CalendarModule;

/** Startseite: was heute ansteht. Spätere Module (Angebote, JARVIS) ergänzen hier ihre Kacheln. */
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
                'inquiries' => Db::all(
                    "SELECT id, number, name, email, company, subject, status, received_at FROM inquiries
                     WHERE status IN ('new', 'open') ORDER BY FIELD(status, 'new') DESC, received_at DESC LIMIT 8"
                ),
                'newInquiries' => (int) Db::value("SELECT COUNT(*) FROM inquiries WHERE status = 'new'"),
                'unsent' => (int) Db::value("SELECT COUNT(*) FROM licenses WHERE status = 'active' AND sent_at IS NULL"),
                'recent' => Db::all(
                    'SELECT a.*, u.name AS user_name FROM audit_log a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.id DESC LIMIT 10'
                ),
            ], 'Cockpit');
        });
    }
}

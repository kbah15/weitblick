<?php
declare(strict_types=1);

/*
 * Aktive Module des Admincenters, in dieser Reihenfolge geladen.
 * Geplant (siehe Notion „Admincenter – Versionen & Änderungsprotokoll“):
 *   1.5.0 JARVIS
 */
return [
    Admincenter\Modules\Dashboard\DashboardModule::class,
    Admincenter\Modules\Inquiries\InquiriesModule::class,
    Admincenter\Modules\Calendar\CalendarModule::class,
    Admincenter\Modules\Sales\SalesModule::class,
    Admincenter\Modules\Customers\CustomersModule::class,
    Admincenter\Modules\Licenses\LicensesModule::class,
    Admincenter\Modules\Products\ProductsModule::class,
    Admincenter\Modules\Email\EmailModule::class,
    Admincenter\Modules\System\SystemModule::class,
];

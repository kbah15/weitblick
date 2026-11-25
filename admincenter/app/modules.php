<?php
declare(strict_types=1);

/*
 * Aktive Module des Admincenters, in dieser Reihenfolge geladen.
 * Neues Modul: Klasse unter app/Modules/<Name>/ anlegen und hier eintragen.
 */
return [
    Admincenter\Modules\Dashboard\DashboardModule::class,
    Admincenter\Modules\Jarvis\JarvisModule::class,
    Admincenter\Modules\Tickets\TicketsModule::class,
    Admincenter\Modules\Inquiries\InquiriesModule::class,
    Admincenter\Modules\Calendar\CalendarModule::class,
    Admincenter\Modules\Sales\SalesModule::class,
    Admincenter\Modules\Customers\CustomersModule::class,
    Admincenter\Modules\Licenses\LicensesModule::class,
    Admincenter\Modules\Products\ProductsModule::class,
    Admincenter\Modules\Updates\UpdatesModule::class,
    Admincenter\Modules\Email\EmailModule::class,
    Admincenter\Modules\System\SystemModule::class,
];

<?php
declare(strict_types=1);

namespace Admincenter\Sales;

use Admincenter\Core\Settings;
use Admincenter\Mail\MailDesign;

/** Firmendaten für Angebote (Briefkopf, Fußzeile, Steuer). Gepflegt unter Angebote → Einstellungen. */
final class Company
{
    public const FIELDS = [
        'company.name' => 'WEITBLICK',
        'company.address' => '',
        'company.phone' => '',
        'company.email' => '',
        'company.web' => 'www.weitblick.at',
        'company.uid' => '',
        'company.register' => '',
        'company.bank' => '',
        'company.iban' => '',
        'company.bic' => '',
        'company.tax_rate' => '20',
        'company.small_business' => '0',
        'company.validity_days' => '30',
        'company.payment_terms' => 'Zahlbar innerhalb von 14 Tagen nach Rechnungserhalt ohne Abzug.',
        'quote.intro' => "Sehr geehrte Damen und Herren,\n\nvielen Dank für Ihre Anfrage. Gerne bieten wir Ihnen an:",
        'quote.closing' => "Wir freuen uns auf Ihre Zusage. Bei Fragen sind wir gerne für Sie da.\n\nFreundliche Grüße",
    ];

    public const SMALL_BUSINESS_NOTE = 'Umsatzsteuerbefreit – Kleinunternehmer gemäß § 6 Abs. 1 Z 27 UStG.';

    public static function get(string $key): string
    {
        if ($key === 'company.email') {
            return Settings::get($key, MailDesign::get('mail.reply_to') ?: MailDesign::get('mail.from_email'));
        }
        if ($key === 'company.name') {
            return Settings::get($key, MailDesign::get('mail.brand_name'));
        }
        return Settings::get($key, self::FIELDS[$key] ?? '');
    }

    /** @return array<string, string> */
    public static function all(): array
    {
        $out = [];
        foreach (array_keys(self::FIELDS) as $k) {
            $out[$k] = self::get($k);
        }
        return $out;
    }

    public static function taxRate(): float
    {
        return self::smallBusiness() ? 0.0 : (float) str_replace(',', '.', self::get('company.tax_rate'));
    }

    public static function smallBusiness(): bool
    {
        return self::get('company.small_business') === '1';
    }
}

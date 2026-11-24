<?php
declare(strict_types=1);

namespace Admincenter\Sales;

use Admincenter\Mail\MailDesign;
use Admincenter\Pdf\PdfDocument;

/** Angebot als PDF im Stil des E-Mail-Designers (Logo, Hauptfarbe) mit Firmendaten aus den Einstellungen. */
final class QuotePdf
{
    private const L = 56.0;      // linker Rand
    private const R = 539.0;     // rechter Rand
    private const BOTTOM = 760.0; // ab hier neue Seite

    public static function render(int $quoteId): string
    {
        $q = SalesService::quote($quoteId);
        $items = SalesService::items($quoteId);
        $taxes = SalesService::taxBreakdown($quoteId);
        $c = Company::all();
        $primary = MailDesign::get('mail.color_primary');
        $primary = MailDesign::isColor($primary) ? $primary : '#0f4c75';
        $muted = '#66717d';

        $pdf = new PdfDocument('Angebot ' . $q['number']);
        $pdf->addPage();
        $logo = self::logoJpeg();
        if ($logo !== null && $pdf->setJpeg($logo)) {
            $pdf->image(self::L, 40, 200, 52);
        } else {
            $pdf->text(self::L, 72, $c['company.name'], 20, true, 'L', $primary);
        }
        // Absenderblock rechts
        $y = 48;
        foreach (array_filter(array_merge([$c['company.name']], explode("\n", $c['company.address']), [$c['company.phone'], $c['company.email'], $c['company.web']])) as $i => $line) {
            $pdf->text(self::R, $y, trim($line), 8.5, $i === 0, 'R', $i === 0 ? '#1c2733' : $muted);
            $y += 11;
        }
        $pdf->line(self::L, max(110, $y + 6), self::R, max(110, $y + 6), 1.5, $primary);

        // Empfänger
        $y = max(140, $y + 30);
        $pdf->text(self::L, $y - 14, $c['company.name'] . ' · ' . str_replace("\n", ', ', $c['company.address']), 6.5, false, 'L', $muted);
        foreach (explode("\n", (string) $q['recipient']) as $i => $line) {
            $pdf->text(self::L, $y + $i * 13, trim($line), 10.5, $i === 0);
        }
        // Angebotsdaten rechts
        $facts = [
            'Angebot' => (string) $q['number'],
            'Datum' => date('d.m.Y', (int) strtotime((string) $q['quote_date'])),
            'Gültig bis' => $q['valid_until'] ? date('d.m.Y', (int) strtotime((string) $q['valid_until'])) : '–',
        ];
        if ($q['inquiry_number']) {
            $facts['Ihre Anfrage'] = (string) $q['inquiry_number'];
        }
        $fy = $y;
        foreach ($facts as $k => $v) {
            $pdf->text(400, $fy, $k, 9, false, 'L', $muted);
            $pdf->text(self::R, $fy, $v, 9, true, 'R');
            $fy += 13;
        }

        $y = max($y + 13 * 5, $fy) + 24;
        $pdf->text(self::L, $y, 'Angebot ' . $q['number'], 16, true, 'L', $primary);
        $y += 18;
        foreach ($pdf->wrap((string) $q['title'], self::R - self::L, 11, true) as $line) {
            $pdf->text(self::L, $y, $line, 11, true);
            $y += 14;
        }
        $y += 8;
        foreach ($pdf->wrap((string) ($q['intro'] ?? ''), self::R - self::L, 10) as $line) {
            [$pdf, $y] = self::room($pdf, $y, 13);
            $pdf->text(self::L, $y, $line, 10);
            $y += 13;
        }
        $y += 10;

        // Tabelle
        $cols = ['pos' => self::L, 'desc' => self::L + 26, 'qty' => 352, 'unit' => 358, 'price' => 462, 'total' => self::R];
        $head = static function (PdfDocument $pdf, float $y) use ($cols, $primary): float {
            $pdf->rect(self::L - 4, $y - 12, self::R - self::L + 8, 18, $primary);
            $pdf->text($cols['pos'], $y, 'Pos.', 8.5, true, 'L', '#ffffff');
            $pdf->text($cols['desc'], $y, 'Beschreibung', 8.5, true, 'L', '#ffffff');
            $pdf->text($cols['qty'], $y, 'Menge', 8.5, true, 'R', '#ffffff');
            $pdf->text($cols['price'], $y, 'Einzelpreis', 8.5, true, 'R', '#ffffff');
            $pdf->text($cols['total'], $y, 'Gesamt', 8.5, true, 'R', '#ffffff');
            return $y + 20;
        };
        [$pdf, $y] = self::room($pdf, $y, 60);
        $y = $head($pdf, $y);
        foreach ($items as $it) {
            $lines = $pdf->wrap((string) $it['description'], $cols['qty'] - $cols['desc'] - 40, 9.5);
            $need = count($lines) * 12 + ((float) $it['discount_pct'] > 0 ? 12 : 0) + 8;
            $before = $pdf->pageCount();
            [$pdf, $y] = self::room($pdf, $y, $need);
            if ($pdf->pageCount() !== $before) {
                $y = $head($pdf, $y);
            }
            $pdf->text($cols['pos'], $y, (string) $it['position'], 9.5);
            foreach ($lines as $k => $line) {
                $pdf->text($cols['desc'], $y + $k * 12, $line, 9.5, $k === 0);
            }
            $pdf->text($cols['qty'], $y, SalesService::qty($it['quantity']), 9.5, false, 'R');
            $pdf->text($cols['unit'], $y, (string) $it['unit'], 8.5, false, 'L', $muted);
            $pdf->text($cols['price'], $y, SalesService::money($it['unit_price']), 9.5, false, 'R');
            $pdf->text($cols['total'], $y, SalesService::money($it['line_net']), 9.5, false, 'R');
            if ((float) $it['discount_pct'] > 0) {
                $pdf->text($cols['desc'], $y + count($lines) * 12, 'abzüglich ' . SalesService::qty($it['discount_pct']) . ' % Rabatt', 8.5, false, 'L', $muted);
            }
            $y += $need;
            $pdf->line(self::L, $y - 14, self::R, $y - 14);
        }

        // Summen
        [$pdf, $y] = self::room($pdf, $y, 80);
        $y += 6;
        $sum = static function (string $label, string $value, bool $bold = false) use (&$pdf, &$y): void {
            $pdf->text(400, $y, $label, $bold ? 10.5 : 9.5, $bold);
            $pdf->text(self::R, $y, $value, $bold ? 10.5 : 9.5, $bold, 'R');
            $y += $bold ? 16 : 13;
        };
        $sum('Summe netto', SalesService::money($q['net_total']));
        if ((int) $q['small_business'] === 1) {
            $sum('Umsatzsteuer', SalesService::money(0));
        } else {
            foreach ($taxes as $rate => $t) {
                $sum('USt. ' . SalesService::qty($rate) . ' %', SalesService::money($t['tax']));
            }
        }
        $pdf->line(400, $y - 9, self::R, $y - 9, 0.8, '#1c2733');
        $y += 3;
        $sum('Gesamtbetrag', SalesService::money($q['gross_total']), true);
        $y += 10;

        $tail = [];
        if ((int) $q['small_business'] === 1) {
            $tail[] = Company::SMALL_BUSINESS_NOTE;
        }
        if ($c['company.payment_terms'] !== '') {
            $tail[] = $c['company.payment_terms'];
        }
        if ($q['valid_until']) {
            $tail[] = 'Dieses Angebot ist gültig bis ' . date('d.m.Y', (int) strtotime((string) $q['valid_until'])) . '.';
        }
        $tail[] = '';
        $tail[] = (string) ($q['closing'] ?? '');
        $tail[] = $c['company.name'];
        foreach ($tail as $para) {
            foreach ($pdf->wrap($para, self::R - self::L, 10) as $line) {
                [$pdf, $y] = self::room($pdf, $y, 13);
                $pdf->text(self::L, $y, $line, 10);
                $y += 13;
            }
        }

        // Fußzeile auf jeder Seite
        $foot = array_values(array_filter([
            $c['company.name'] . ($c['company.register'] !== '' ? ' · ' . $c['company.register'] : ''),
            $c['company.uid'] !== '' ? 'UID ' . $c['company.uid'] : '',
            trim(($c['company.bank'] !== '' ? $c['company.bank'] . ' · ' : '') . ($c['company.iban'] !== '' ? 'IBAN ' . $c['company.iban'] : '') . ($c['company.bic'] !== '' ? ' · BIC ' . $c['company.bic'] : '')),
        ]));
        $pages = $pdf->pageCount();
        for ($p = 0; $p < $pages; $p++) {
            $fy = 800;
            foreach ($foot as $line) {
                $pdf->text(self::L, $fy, $line, 7.5, false, 'L', $muted, $p);
                $fy += 10;
            }
            $pdf->text(self::R, 800, 'Seite ' . ($p + 1) . ' von ' . $pages, 7.5, false, 'R', $muted, $p);
        }
        return $pdf->output();
    }

    /** Bei Platzmangel neue Seite beginnen. @return array{0: PdfDocument, 1: float} */
    private static function room(PdfDocument $pdf, float $y, float $need): array
    {
        if ($y + $need > self::BOTTOM) {
            $pdf->addPage();
            return [$pdf, 60.0];
        }
        return [$pdf, $y];
    }

    /** Logo aus dem E-Mail-Designer als JPEG (PNG/GIF/WebP über GD, Transparenz auf Weiß). */
    private static function logoJpeg(): ?string
    {
        $url = MailDesign::get('mail.logo_url');
        if ($url === '' || !preg_match('#/uploads/(logo-[a-f0-9]+\.(png|jpe?g|gif|webp))$#i', $url, $m)) {
            return null;
        }
        $file = AC_ROOT . '/public/uploads/' . $m[1];
        if (!is_file($file)) {
            return null;
        }
        $data = (string) file_get_contents($file);
        $info = @getimagesizefromstring($data);
        if ($info === false) {
            return null;
        }
        if ($info[2] === IMAGETYPE_JPEG) {
            return $data;
        }
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }
        $src = @imagecreatefromstring($data);
        if ($src === false) {
            return null;
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $dst = imagecreatetruecolor($w, $h);
        imagefill($dst, 0, 0, (int) imagecolorallocate($dst, 255, 255, 255));
        imagecopy($dst, $src, 0, 0, 0, 0, $w, $h);
        ob_start();
        imagejpeg($dst, null, 90);
        return (string) ob_get_clean();
    }
}

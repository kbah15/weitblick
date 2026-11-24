<?php
declare(strict_types=1);

namespace Admincenter\Sales;

use Admincenter\Core\Http;
use Admincenter\Core\RateLimit;
use Admincenter\Mail\MailDesign;

/** Online-Angebot für den Kunden: ansehen, PDF laden, annehmen oder ablehnen. Zugang nur über den geheimen Link. */
final class PublicQuote
{
    public static function handle(string $method, string $path): never
    {
        $ip = Http::ip();
        if (RateLimit::tooMany('quote', $ip, 20, 15)) {
            self::page('Zu viele Versuche', '<p>Bitte versuchen Sie es später noch einmal.</p>', 429);
        }
        $token = $method === 'POST' ? Http::post('t') : Http::query('t');
        $q = SalesService::quoteByToken($token);
        if ($q === null) {
            RateLimit::hit('quote', $ip);
            self::page('Angebot nicht gefunden', '<p>Dieser Link ist ungültig. Bitte verwenden Sie den Link aus unserer E-Mail.</p>', 404);
        }
        if ($q['status'] === 'draft') {
            self::page('Angebot noch nicht freigegeben', '<p>Dieses Angebot ist noch in Bearbeitung.</p>', 404);
        }
        if ($path === '/api/v1/angebot/pdf') {
            $pdf = QuotePdf::render((int) $q['id']);
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="' . $q['number'] . '.pdf"');
            header('Cache-Control: no-store');
            echo $pdf;
            exit;
        }
        $msg = '';
        if ($method === 'POST') {
            $accept = Http::post('decision') === 'accept';
            $name = mb_substr(trim(Http::post('name')), 0, 120);
            $note = mb_substr(trim(Http::post('note')), 0, 200);
            if ($accept && $name === '') {
                $msg = '<p class="err">Bitte geben Sie Ihren Namen an.</p>';
            } else {
                try {
                    SalesService::decide((int) $q['id'], $accept, trim(($name !== '' ? "$name: " : '') . $note, ': '), null, true);
                    $q = SalesService::quote((int) $q['id']);
                } catch (SalesException $e) {
                    $msg = '<p class="err">' . self::e($e->getMessage()) . '</p>';
                }
            }
        }
        self::page('Angebot ' . $q['number'], $msg . self::body($q, $token));
    }

    /** @param array<string, mixed> $q */
    private static function body(array $q, string $token): string
    {
        $items = SalesService::items((int) $q['id']);
        $taxes = SalesService::taxBreakdown((int) $q['id']);
        $rows = '';
        foreach ($items as $it) {
            $rows .= '<tr><td>' . self::e($it['position']) . '</td><td>' . nl2br(self::e($it['description']))
                . ((float) $it['discount_pct'] > 0 ? '<br><small>− ' . self::e(SalesService::qty($it['discount_pct'])) . ' % Rabatt</small>' : '')
                . '</td><td class="n">' . self::e(SalesService::qty($it['quantity']) . ' ' . $it['unit']) . '</td><td class="n">' . self::e(SalesService::money($it['unit_price']))
                . '</td><td class="n">' . self::e(SalesService::money($it['line_net'])) . '</td></tr>';
        }
        $rows .= '<tr class="s"><td></td><td>Summe netto</td><td></td><td></td><td class="n">' . self::e(SalesService::money($q['net_total'])) . '</td></tr>';
        if ((int) $q['small_business'] === 1) {
            $rows .= '<tr class="s"><td></td><td>' . self::e(Company::SMALL_BUSINESS_NOTE) . '</td><td></td><td></td><td class="n">€ 0,00</td></tr>';
        } else {
            foreach ($taxes as $rate => $t) {
                $rows .= '<tr class="s"><td></td><td>USt. ' . self::e(SalesService::qty($rate)) . ' %</td><td></td><td></td><td class="n">' . self::e(SalesService::money($t['tax'])) . '</td></tr>';
            }
        }
        $rows .= '<tr class="s t"><td></td><td>Gesamtbetrag</td><td></td><td></td><td class="n">' . self::e(SalesService::money($q['gross_total'])) . '</td></tr>';

        $pdf = Http::url('/api/v1/angebot/pdf?t=' . $token);
        $html = '<p class="meta">Angebot <strong>' . self::e($q['number']) . '</strong> vom ' . self::e(date('d.m.Y', (int) strtotime((string) $q['quote_date'])))
            . ($q['valid_until'] ? ' · gültig bis ' . self::e(date('d.m.Y', (int) strtotime((string) $q['valid_until']))) : '') . '</p>'
            . '<h2>' . self::e($q['title']) . '</h2>'
            . '<p class="pre">' . self::e($q['intro'] ?? '') . '</p>'
            . '<table>' . '<tr><th>Pos.</th><th>Beschreibung</th><th class="n">Menge</th><th class="n">Einzelpreis</th><th class="n">Gesamt</th></tr>' . $rows . '</table>'
            . '<p><a class="btn sec" href="' . self::e($pdf) . '">Angebot als PDF</a></p>';

        if ($q['status'] === 'accepted') {
            return $html . '<div class="ok">Vielen Dank! Sie haben dieses Angebot am ' . self::e(date('d.m.Y', (int) strtotime((string) $q['decided_at']))) . ' angenommen. Wir melden uns in Kürze.</div>';
        }
        if ($q['status'] === 'declined') {
            return $html . '<div class="info">Dieses Angebot wurde abgelehnt. Wenn Sie es sich anders überlegen, melden Sie sich gerne bei uns.</div>';
        }
        if (SalesService::expired($q)) {
            return $html . '<div class="info">Dieses Angebot ist abgelaufen. Gerne erstellen wir Ihnen ein neues – antworten Sie einfach auf unsere E-Mail.</div>';
        }
        $action = self::e(Http::url('/api/v1/angebot'));
        $t = self::e($token);
        return $html
            . '<form method="post" action="' . $action . '" class="box"><input type="hidden" name="t" value="' . $t . '"><input type="hidden" name="decision" value="accept">'
            . '<h3>Angebot annehmen</h3><label>Ihr Name<input name="name" required maxlength="120"></label>'
            . '<label>Anmerkung (optional)<input name="note" maxlength="200"></label>'
            . '<button class="btn">Angebot verbindlich annehmen</button></form>'
            . '<details><summary>Angebot ablehnen</summary><form method="post" action="' . $action . '" class="box"><input type="hidden" name="t" value="' . $t . '"><input type="hidden" name="decision" value="decline">'
            . '<label>Ihr Name (optional)<input name="name" maxlength="120"></label><label>Grund (optional)<input name="note" maxlength="200"></label>'
            . '<button class="btn sec">Angebot ablehnen</button></form></details>';
    }

    private static function page(string $title, string $content, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src https: data:; form-action 'self'; frame-ancestors 'none'");
        $primary = MailDesign::get('mail.color_primary');
        $primary = MailDesign::isColor($primary) ? $primary : '#0f4c75';
        $logo = MailDesign::get('mail.logo_url');
        $brand = self::e(Company::get('company.name'));
        $head = preg_match('#^https?://#i', $logo) ? '<img src="' . self::e($logo) . '" alt="' . $brand . '">' : '<strong>' . $brand . '</strong>';
        echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
            . '<title>' . self::e($title) . ' · ' . $brand . '</title><style>'
            . 'body{margin:0;background:#f4f6f8;font:15px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:#1c2733}'
            . '.w{max-width:760px;margin:24px auto;background:#fff;border-radius:10px;overflow:hidden;border:1px solid #dde2e7}'
            . 'header{padding:18px 24px;border-bottom:4px solid ' . $primary . '}header img{max-height:52px;max-width:220px}header strong{font-size:22px;color:' . $primary . '}'
            . 'main{padding:20px 24px}h1{font-size:1.3rem;margin:0 0 8px}h2{font-size:1.1rem;margin:12px 0}.meta{color:#66717d;margin:0}.pre{white-space:pre-line}'
            . 'table{width:100%;border-collapse:collapse;margin:12px 0}th,td{text-align:left;padding:8px 6px;border-bottom:1px solid #e3e7eb;vertical-align:top}th{font-size:.85rem;color:#66717d}.n{text-align:right;white-space:nowrap}'
            . 'tr.s td{border:0;padding:3px 6px}tr.t td{font-weight:700;border-top:2px solid #1c2733;padding-top:8px}'
            . '.btn{display:inline-block;background:' . $primary . ';color:#fff;border:0;border-radius:6px;padding:12px 20px;font:inherit;font-weight:600;cursor:pointer;text-decoration:none}.btn.sec{background:#fff;color:' . $primary . ';border:1px solid ' . $primary . '}'
            . '.box{background:#f6f8fa;border-radius:8px;padding:16px;margin:16px 0}.box h3{margin:0 0 8px}label{display:block;margin-bottom:10px;font-weight:600;font-size:.9rem}input{display:block;width:100%;box-sizing:border-box;margin-top:4px;padding:9px 10px;border:1px solid #cfd6dd;border-radius:6px;font:inherit}'
            . '.ok{background:#e3f4ea;color:#1f7a4d;padding:14px;border-radius:8px}.info{background:#fff4d6;color:#8a5a00;padding:14px;border-radius:8px}.err{background:#fbe5e5;color:#a12a2a;padding:10px 14px;border-radius:8px}'
            . 'details summary{cursor:pointer;color:#66717d;margin-top:8px}footer{padding:14px 24px;background:#fafbfc;border-top:1px solid #e3e7eb;color:#66717d;font-size:12px;white-space:pre-line}'
            . '@media(max-width:600px){.w{margin:0;border-radius:0}th:nth-child(4),td:nth-child(4){display:none}}'
            . '</style></head><body><div class="w"><header>' . $head . '</header><main><h1>' . self::e($title) . '</h1>' . $content . '</main>'
            . '<footer>' . self::e(MailDesign::get('mail.footer')) . '</footer></div></body></html>';
        exit;
    }

    private static function e(mixed $v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

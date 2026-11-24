<?php
declare(strict_types=1);

namespace Admincenter\Sales;

use Admincenter\Core\Audit;
use Admincenter\Core\Db;
use Admincenter\Core\Http;
use Admincenter\Core\Mailer;
use Admincenter\Inquiries\InquiryService;

/** Angebote (mit Positionen, PDF, Versand, Online-Annahme) und Aufträge. */
final class SalesService
{
    public const QUOTE_STATUS = ['draft' => 'Entwurf', 'sent' => 'Gesendet', 'accepted' => 'Angenommen', 'declined' => 'Abgelehnt'];
    public const ORDER_STATUS = ['open' => 'Offen', 'in_progress' => 'In Arbeit', 'done' => 'Erledigt', 'cancelled' => 'Storniert'];
    public const UNITS = ['Stk.', 'Lizenz', 'Lizenz/Jahr', 'Lizenz/Monat', 'Std.', 'Tag', 'Monat', 'Jahr', 'Pauschale'];

    /** Zahl aus Eingabe wie "1.234,50", "1234.5" oder "12" */
    public static function number(string $v): float
    {
        $v = trim(str_replace([' ', '€', "\u{00A0}"], '', $v));
        if ($v === '') {
            return 0.0;
        }
        if (str_contains($v, ',')) {
            $v = str_replace(['.', ','], ['', '.'], $v);
        }
        return is_numeric($v) ? (float) $v : 0.0;
    }

    public static function money(float|string|null $v): string
    {
        return '€ ' . number_format((float) $v, 2, ',', '.');
    }

    public static function qty(float|string $v): string
    {
        $f = (float) $v;
        return fmod($f, 1.0) === 0.0 ? number_format($f, 0, ',', '.') : rtrim(number_format($f, 2, ',', '.'), '0');
    }

    /** Nächste Nummer je Jahr, z. B. AN-2026-0001 */
    public static function nextNumber(string $table, string $prefix): string
    {
        $year = date('Y');
        $like = "$prefix-$year-%";
        $max = (string) (Db::value("SELECT MAX(number) FROM $table WHERE number LIKE ?", [$like]) ?? '');
        $n = $max === '' ? 1 : (int) substr($max, strrpos($max, '-') + 1) + 1;
        return sprintf('%s-%s-%04d', $prefix, $year, $n);
    }

    /**
     * Positionen prüfen und rechnen.
     * @param list<array<string, mixed>> $rows
     * @return array{items: list<array<string, mixed>>, net: float, tax: float, gross: float, taxes: array<string, array{net: float, tax: float}>}
     */
    public static function calculate(array $rows, bool $smallBusiness): array
    {
        $items = [];
        $taxes = [];
        $net = 0.0;
        foreach ($rows as $r) {
            $desc = trim(str_replace("\r\n", "\n", (string) ($r['description'] ?? '')));
            $qty = is_string($r['quantity'] ?? null) ? self::number($r['quantity']) : (float) ($r['quantity'] ?? 0);
            $price = is_string($r['unit_price'] ?? null) ? self::number($r['unit_price']) : (float) ($r['unit_price'] ?? 0);
            if ($desc === '' && $price == 0.0) {
                continue; // leere Zeile
            }
            if ($desc === '') {
                throw new SalesException('Jede Position braucht eine Beschreibung.');
            }
            $disc = min(100.0, max(0.0, is_string($r['discount_pct'] ?? null) ? self::number($r['discount_pct']) : (float) ($r['discount_pct'] ?? 0)));
            $rate = $smallBusiness ? 0.0 : max(0.0, is_string($r['tax_rate'] ?? null) ? self::number($r['tax_rate']) : (float) ($r['tax_rate'] ?? Company::taxRate()));
            $unit = mb_substr(trim((string) ($r['unit'] ?? '')) ?: 'Stk.', 0, 20);
            $line = round($qty * $price * (1 - $disc / 100), 2);
            $items[] = [
                'position' => count($items) + 1,
                'product_id' => (int) ($r['product_id'] ?? 0) ?: null,
                'description' => mb_substr($desc, 0, 5000),
                'quantity' => round($qty, 2),
                'unit' => $unit,
                'unit_price' => round($price, 2),
                'discount_pct' => round($disc, 2),
                'tax_rate' => round($rate, 2),
                'line_net' => $line,
            ];
            $net += $line;
            $key = number_format($rate, 2, '.', '');
            $taxes[$key]['net'] = ($taxes[$key]['net'] ?? 0) + $line;
        }
        $tax = 0.0;
        foreach ($taxes as $k => $t) {
            $taxes[$k]['tax'] = round($t['net'] * (float) $k / 100, 2);
            $tax += $taxes[$k]['tax'];
        }
        ksort($taxes);
        return ['items' => $items, 'net' => round($net, 2), 'tax' => round($tax, 2), 'gross' => round($net + $tax, 2), 'taxes' => $taxes];
    }

    /**
     * Angebot anlegen oder ändern (nur Entwürfe und gesendete, nicht entschiedene).
     * @param array<string, mixed> $in title, recipient, email, customer_id, inquiry_id, quote_date, valid_until, intro, closing
     * @param list<array<string, mixed>> $rows Positionen
     */
    public static function saveQuote(?int $id, array $in, array $rows, ?int $userId): int
    {
        $title = trim(preg_replace('/\s+/u', ' ', (string) ($in['title'] ?? '')) ?? '');
        $recipient = trim(str_replace("\r\n", "\n", (string) ($in['recipient'] ?? '')));
        $email = mb_strtolower(trim((string) ($in['email'] ?? '')));
        if ($title === '') {
            throw new SalesException('Bitte einen Titel angeben (z. B. „SafetyHub für 12 Mitarbeiter“).');
        }
        if ($recipient === '') {
            throw new SalesException('Bitte den Empfänger (Firma, Name, Adresse) angeben.');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new SalesException('Die E-Mail-Adresse ist ungültig.');
        }
        $date = self::date((string) ($in['quote_date'] ?? '')) ?? date('Y-m-d');
        $valid = ($in['valid_until'] ?? '') === '' ? null : self::date((string) $in['valid_until']);
        if (($in['valid_until'] ?? '') !== '' && $valid === null) {
            throw new SalesException('„Gültig bis“ ist kein gültiges Datum.');
        }
        $small = $id === null ? Company::smallBusiness() : (bool) self::quote($id)['small_business'];
        $calc = self::calculate($rows, $small);
        if (!$calc['items']) {
            throw new SalesException('Bitte mindestens eine Position eintragen.');
        }
        $customerId = (int) ($in['customer_id'] ?? 0) ?: null;
        $inquiryId = (int) ($in['inquiry_id'] ?? 0) ?: null;
        $now = Db::now();
        $data = [
            'title' => mb_substr($title, 0, 255),
            'recipient' => mb_substr($recipient, 0, 1000),
            'email' => $email ?: null,
            'customer_id' => $customerId,
            'inquiry_id' => $inquiryId,
            'quote_date' => $date,
            'valid_until' => $valid,
            'intro' => trim(str_replace("\r\n", "\n", (string) ($in['intro'] ?? ''))) ?: null,
            'closing' => trim(str_replace("\r\n", "\n", (string) ($in['closing'] ?? ''))) ?: null,
            'net_total' => $calc['net'],
            'tax_total' => $calc['tax'],
            'gross_total' => $calc['gross'],
            'updated_at' => $now,
        ];
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            if ($id === null) {
                $id = Db::insert('quotes', $data + [
                    'number' => self::nextNumber('quotes', 'AN'),
                    'status' => 'draft',
                    'small_business' => $small ? 1 : 0,
                    'public_token' => bin2hex(random_bytes(24)),
                    'created_by' => $userId,
                    'created_at' => $now,
                ]);
            } else {
                $q = self::quote($id);
                if (in_array($q['status'], ['accepted', 'declined'], true)) {
                    throw new SalesException('Ein angenommenes oder abgelehntes Angebot kann nicht mehr geändert werden. Bitte kopieren.');
                }
                Db::update('quotes', $id, $data);
                Db::run('DELETE FROM quote_items WHERE quote_id = ?', [$id]);
            }
            foreach ($calc['items'] as $item) {
                Db::insert('quote_items', $item + ['quote_id' => $id]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        Audit::log('angebot_gespeichert', 'quote', $id, (string) self::quote($id)['number']);
        return $id;
    }

    /** Kopie als neuer Entwurf (z. B. nach Ablehnung mit geändertem Preis). */
    public static function copyQuote(int $id, ?int $userId): int
    {
        $q = self::quote($id);
        $rows = self::items($id);
        return self::saveQuote(null, ['quote_date' => date('Y-m-d'), 'valid_until' => self::defaultValidUntil()] + $q, $rows, $userId);
    }

    /** @return array<string, mixed> */
    public static function quote(int $id): array
    {
        $q = Db::one(
            'SELECT q.*, c.name AS customer_name, i.number AS inquiry_number, o.id AS order_id, o.number AS order_number
             FROM quotes q LEFT JOIN customers c ON c.id = q.customer_id LEFT JOIN inquiries i ON i.id = q.inquiry_id
             LEFT JOIN orders o ON o.quote_id = q.id WHERE q.id = ?',
            [$id]
        );
        if ($q === null) {
            throw new SalesException('Angebot nicht gefunden.');
        }
        return $q;
    }

    /** @return array<string, mixed>|null */
    public static function quoteByToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
            return null;
        }
        $id = Db::value('SELECT id FROM quotes WHERE public_token = ?', [$token]);
        return $id === null ? null : self::quote((int) $id);
    }

    /** @return list<array<string, mixed>> */
    public static function items(int $quoteId): array
    {
        return Db::all('SELECT * FROM quote_items WHERE quote_id = ? ORDER BY position', [$quoteId]);
    }

    /** @return array<string, array{net: float, tax: float}> */
    public static function taxBreakdown(int $quoteId): array
    {
        $q = self::quote($quoteId);
        return self::calculate(self::items($quoteId), (bool) $q['small_business'])['taxes'];
    }

    public static function expired(array $q): bool
    {
        return $q['status'] === 'sent' && $q['valid_until'] !== null && $q['valid_until'] < date('Y-m-d');
    }

    public static function defaultValidUntil(): string
    {
        return date('Y-m-d', strtotime('+' . max(1, (int) Company::get('company.validity_days')) . ' days'));
    }

    public static function publicUrl(array $q): string
    {
        return Http::absoluteUrl('/api/v1/angebot?t=' . $q['public_token']);
    }

    /** Angebot als PDF an den Kunden senden (mit Link zum Online-Annehmen). */
    public static function send(int $id, string $to, ?int $userId): void
    {
        $q = self::quote($id);
        $to = mb_strtolower(trim($to));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new SalesException('Bitte eine gültige E-Mail-Adresse angeben.');
        }
        if (in_array($q['status'], ['accepted', 'declined'], true)) {
            throw new SalesException('Das Angebot ist bereits entschieden.');
        }
        $pdf = QuotePdf::render($id);
        $ok = Mailer::sendTemplate($to, 'quote_send', self::vars($q), InquiryService::replyAddress(), [
            ['name' => $q['number'] . '.pdf', 'type' => 'application/pdf', 'data' => $pdf],
        ]);
        if (!$ok) {
            throw new SalesException('Das Angebot konnte nicht gesendet werden.');
        }
        $now = Db::now();
        Db::run("UPDATE quotes SET status = 'sent', sent_at = ?, email = ?, updated_at = ? WHERE id = ?", [$now, $to, $now, $id]);
        Audit::log('angebot_gesendet', 'quote', $id, $q['number'] . " an $to");
        if ($q['inquiry_id']) {
            InquiryService::note((int) $q['inquiry_id'], 'Angebot ' . $q['number'] . ' (' . self::money($q['gross_total']) . ') gesendet an ' . $to, $userId);
            Db::run("UPDATE inquiries SET status = 'waiting', updated_at = ? WHERE id = ? AND status IN ('new', 'open')", [$now, $q['inquiry_id']]);
        }
    }

    /** Annahme oder Ablehnung – im Admincenter oder online durch den Kunden. */
    public static function decide(int $id, bool $accept, string $note, ?int $userId, bool $online = false): ?int
    {
        $q = self::quote($id);
        if (!in_array($q['status'], ['draft', 'sent'], true)) {
            throw new SalesException('Das Angebot ist bereits entschieden.');
        }
        if ($online && ($q['status'] !== 'sent' || self::expired($q))) {
            throw new SalesException('Dieses Angebot kann online nicht mehr angenommen werden. Bitte melden Sie sich bei uns.');
        }
        $now = Db::now();
        $status = $accept ? 'accepted' : 'declined';
        Db::run('UPDATE quotes SET status = ?, decided_at = ?, decided_note = ?, updated_at = ? WHERE id = ?', [$status, $now, mb_substr(trim($note), 0, 255) ?: null, $now, $id]);
        Audit::log($accept ? 'angebot_angenommen' : 'angebot_abgelehnt', 'quote', $id, $q['number'] . ($online ? ' (online)' : '') . ($note !== '' ? " · $note" : ''));
        if ($q['inquiry_id']) {
            InquiryService::note((int) $q['inquiry_id'], 'Angebot ' . $q['number'] . ($accept ? ' angenommen' : ' abgelehnt') . ($online ? ' (online durch den Kunden)' : '') . ($note !== '' ? ": $note" : ''), $userId);
            Db::run("UPDATE inquiries SET status = ?, updated_at = ? WHERE id = ? AND status <> 'spam'", [$accept ? 'done' : 'open', $now, $q['inquiry_id']]);
        }
        $orderId = $accept ? self::createOrderFromQuote($id, $userId) : null;
        if ($online) {
            foreach (InquiryService::notifyAddresses() as $addr) {
                Mailer::sendTemplate($addr, 'quote_decided', self::vars(self::quote($id)) + [
                    'entscheidung' => $accept ? 'angenommen' : 'abgelehnt',
                    'bemerkung' => $note,
                ]);
            }
        }
        return $orderId;
    }

    // ------------------------------------------------------------------ Aufträge

    public static function createOrderFromQuote(int $quoteId, ?int $userId): int
    {
        $q = self::quote($quoteId);
        if ($q['order_id']) {
            return (int) $q['order_id'];
        }
        if ($q['status'] !== 'accepted') {
            throw new SalesException('Nur angenommene Angebote werden zum Auftrag.');
        }
        return self::saveOrder(null, [
            'title' => $q['title'],
            'customer_id' => $q['customer_id'],
            'inquiry_id' => $q['inquiry_id'],
            'net_total' => $q['net_total'],
            'gross_total' => $q['gross_total'],
            'notes' => 'Aus Angebot ' . $q['number'],
        ], $userId, $quoteId);
    }

    /** @param array<string, mixed> $in */
    public static function saveOrder(?int $id, array $in, ?int $userId, ?int $quoteId = null): int
    {
        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '') {
            throw new SalesException('Bitte einen Titel angeben.');
        }
        $due = ($in['due_date'] ?? '') === '' ? null : self::date((string) $in['due_date']);
        $status = (string) ($in['status'] ?? 'open');
        if (!isset(self::ORDER_STATUS[$status])) {
            $status = 'open';
        }
        $net = is_string($in['net_total'] ?? null) ? self::number($in['net_total']) : (float) ($in['net_total'] ?? 0);
        $gross = is_string($in['gross_total'] ?? null) ? self::number($in['gross_total']) : (float) ($in['gross_total'] ?? 0);
        if ($gross == 0.0 && $net > 0) {
            $gross = round($net * (1 + Company::taxRate() / 100), 2);
        }
        $now = Db::now();
        $data = [
            'title' => mb_substr($title, 0, 255),
            'status' => $status,
            'customer_id' => (int) ($in['customer_id'] ?? 0) ?: null,
            'inquiry_id' => (int) ($in['inquiry_id'] ?? 0) ?: null,
            'net_total' => round($net, 2),
            'gross_total' => round($gross, 2),
            'due_date' => $due,
            'assigned_to' => (int) ($in['assigned_to'] ?? 0) ?: null,
            'notes' => trim(str_replace("\r\n", "\n", (string) ($in['notes'] ?? ''))) ?: null,
            'updated_at' => $now,
        ];
        if ($id === null) {
            $id = Db::insert('orders', $data + [
                'number' => self::nextNumber('orders', 'AU'),
                'quote_id' => $quoteId,
                'created_by' => $userId,
                'created_at' => $now,
            ]);
            Audit::log('auftrag_angelegt', 'order', $id, (string) Db::value('SELECT number FROM orders WHERE id = ?', [$id]));
        } else {
            $old = self::order($id);
            if ($status === 'done' && $old['status'] !== 'done') {
                $data['done_at'] = $now;
            }
            Db::update('orders', $id, $data);
            Audit::log('auftrag_geaendert', 'order', $id, (string) $old['number'] . ' · ' . self::ORDER_STATUS[$status]);
        }
        return $id;
    }

    /** @return array<string, mixed> */
    public static function order(int $id): array
    {
        $o = Db::one(
            'SELECT o.*, c.name AS customer_name, q.number AS quote_number, i.number AS inquiry_number, u.name AS assigned_name
             FROM orders o LEFT JOIN customers c ON c.id = o.customer_id LEFT JOIN quotes q ON q.id = o.quote_id
             LEFT JOIN inquiries i ON i.id = o.inquiry_id LEFT JOIN users u ON u.id = o.assigned_to WHERE o.id = ?',
            [$id]
        );
        if ($o === null) {
            throw new SalesException('Auftrag nicht gefunden.');
        }
        return $o;
    }

    /** @return array<string, string> */
    public static function vars(array $q): array
    {
        return [
            'nummer' => (string) $q['number'],
            'titel' => (string) $q['title'],
            'empfaenger' => (string) strtok((string) $q['recipient'], "\n"),
            'betrag' => self::money($q['gross_total']),
            'netto' => self::money($q['net_total']),
            'gueltig_bis' => $q['valid_until'] ? date('d.m.Y', (int) strtotime((string) $q['valid_until'])) : '–',
            'link' => self::publicUrl($q),
            'admin_link' => Http::absoluteUrl('/angebote/' . $q['id']),
        ];
    }

    private static function date(string $v): ?string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($v));
        return $d ? $d->format('Y-m-d') : null;
    }
}

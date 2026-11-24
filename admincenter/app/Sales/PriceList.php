<?php
declare(strict_types=1);

namespace Admincenter\Sales;

use Admincenter\Core\Db;
use Admincenter\Licensing\LicenseService;

/**
 * Preisliste für Lizenzen: Staffelpreise je Produkt, Edition und Abrechnung
 * (z. B. SafetyHub Business, pro Jahr: ab 1 Lizenz € 99, ab 5 € 89, ab 25 € 69).
 * Gepflegt unter Produkte → Preise, verwendet im Angebot.
 */
final class PriceList
{
    public const BILLING = ['year' => 'pro Jahr', 'month' => 'pro Monat', 'once' => 'einmalig'];
    public const UNITS = ['year' => 'Lizenz/Jahr', 'month' => 'Lizenz/Monat', 'once' => 'Lizenz'];

    /** Editionen, die verkauft werden (INTERN und TEST nicht). @return list<string> */
    public static function editions(): array
    {
        return array_values(array_diff(LicenseService::EDITIONS, ['INTERN', 'TEST']));
    }

    public static function editionLabel(string $edition): string
    {
        return ucfirst(strtolower($edition));
    }

    /** @return list<array<string, mixed>> */
    public static function tiers(int $productId): array
    {
        $rows = Db::all('SELECT edition, billing, min_seats, unit_price FROM product_prices WHERE product_id = ?', [$productId]);
        $order = array_flip(self::editions());
        $bill = array_flip(array_keys(self::BILLING));
        usort($rows, static fn (array $a, array $b): int => [$order[$a['edition']] ?? 99, $bill[$a['billing']] ?? 9, (int) $a['min_seats']]
            <=> [$order[$b['edition']] ?? 99, $bill[$b['billing']] ?? 9, (int) $b['min_seats']]);
        return $rows;
    }

    /**
     * Preisliste eines Produkts ersetzen. Leere Zeilen (ohne Preis) werden ignoriert.
     * @param list<array<string, mixed>> $rows edition, billing, min_seats, unit_price
     */
    public static function save(int $productId, array $rows, string $setupFee): void
    {
        $clean = [];
        foreach ($rows as $r) {
            $priceIn = trim((string) ($r['unit_price'] ?? ''));
            if ($priceIn === '') {
                continue;
            }
            $edition = strtoupper(trim((string) ($r['edition'] ?? '')));
            $billing = (string) ($r['billing'] ?? 'year');
            $min = (int) ($r['min_seats'] ?? 1);
            $price = SalesService::number($priceIn);
            if (!in_array($edition, self::editions(), true)) {
                throw new SalesException('Unbekannte Edition: ' . $edition);
            }
            if (!isset(self::BILLING[$billing])) {
                throw new SalesException('Unbekannte Abrechnung.');
            }
            if ($min < 1 || $min > 100000) {
                throw new SalesException('„Ab Lizenzen“ muss mindestens 1 sein.');
            }
            if ($price < 0) {
                throw new SalesException('Preise dürfen nicht negativ sein.');
            }
            $key = "$edition|$billing|$min";
            if (isset($clean[$key])) {
                throw new SalesException(sprintf('Die Staffel „%s, %s, ab %d“ steht doppelt in der Liste.', self::editionLabel($edition), self::BILLING[$billing], $min));
            }
            $clean[$key] = ['edition' => $edition, 'billing' => $billing, 'min_seats' => $min, 'unit_price' => round($price, 2)];
        }
        // jede Kombination aus Edition und Abrechnung braucht einen Einstiegspreis ab 1 Lizenz
        foreach ($clean as $c) {
            if (!isset($clean[$c['edition'] . '|' . $c['billing'] . '|1'])) {
                throw new SalesException(sprintf('Für %s (%s) fehlt der Preis ab 1 Lizenz.', self::editionLabel($c['edition']), self::BILLING[$c['billing']]));
            }
        }
        $fee = trim($setupFee) === '' ? null : round(SalesService::number($setupFee), 2);
        if ($fee !== null && $fee < 0) {
            throw new SalesException('Die Einrichtungsgebühr darf nicht negativ sein.');
        }
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            Db::run('DELETE FROM product_prices WHERE product_id = ?', [$productId]);
            foreach ($clean as $c) {
                Db::insert('product_prices', ['product_id' => $productId] + $c);
            }
            Db::run('UPDATE products SET setup_fee = ? WHERE id = ?', [$fee ?: null, $productId]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Preis je Lizenz für eine Anzahl (höchste Staffel, die erreicht ist), null wenn kein Preis hinterlegt. */
    public static function price(int $productId, string $edition, int $seats, string $billing = 'year'): ?float
    {
        $v = Db::value(
            'SELECT unit_price FROM product_prices WHERE product_id = ? AND edition = ? AND billing = ? AND min_seats <= ? ORDER BY min_seats DESC LIMIT 1',
            [$productId, strtoupper($edition), $billing, max(1, $seats)]
        );
        return $v === null || $v === false ? null : (float) $v;
    }

    /** Kurzangabe für Listen, z. B. „ab € 69,00 / Lizenz/Jahr“. */
    public static function summary(int $productId): string
    {
        $t = self::tiers($productId);
        if (!$t) {
            return '';
        }
        $min = null;
        foreach ($t as $r) {
            if ($min === null || (float) $r['unit_price'] < (float) $min['unit_price']) {
                $min = $r;
            }
        }
        return 'ab ' . SalesService::money($min['unit_price']) . ' / ' . self::UNITS[$min['billing']];
    }

    /**
     * Auswahl im Angebot: je Produkt, Edition und Abrechnung ein Eintrag mit Staffeln;
     * Produkte ohne Preisliste erscheinen einfach mit Namen.
     * @return list<array{product_id: int, product: string, label: string, name: string, unit: string, tiers: list<array{0: int, 1: float}>, setup_fee: float}>
     */
    public static function options(): array
    {
        $out = [];
        foreach (Db::all('SELECT id, name, setup_fee FROM products WHERE active = 1 ORDER BY name') as $p) {
            $groups = [];
            foreach (self::tiers((int) $p['id']) as $t) {
                $groups[$t['edition'] . '|' . $t['billing']][] = [(int) $t['min_seats'], (float) $t['unit_price']];
            }
            $fee = (float) ($p['setup_fee'] ?? 0);
            if (!$groups) {
                $out[] = ['product_id' => (int) $p['id'], 'product' => (string) $p['name'], 'label' => (string) $p['name'], 'name' => (string) $p['name'], 'unit' => 'Lizenz', 'tiers' => [], 'setup_fee' => $fee];
                continue;
            }
            foreach ($groups as $key => $tiers) {
                [$edition, $billing] = explode('|', $key);
                $name = $p['name'] . ' ' . self::editionLabel($edition);
                $out[] = [
                    'product_id' => (int) $p['id'],
                    'product' => (string) $p['name'],
                    'label' => $name . ' (' . self::BILLING[$billing] . ')',
                    'name' => $name . match ($billing) { 'year' => ' – Jahreslizenz', 'month' => ' – Monatslizenz', default => ' – Lizenz' },
                    'unit' => self::UNITS[$billing],
                    'tiers' => $tiers,
                    'setup_fee' => $fee,
                ];
            }
        }
        return $out;
    }

    /** Preis aus Staffeln für eine Menge. @param list<array{0: int, 1: float}> $tiers */
    public static function fromTiers(array $tiers, float $qty): ?float
    {
        $best = null;
        foreach ($tiers as [$min, $price]) {
            if ($qty >= $min && ($best === null || $min >= $best[0])) {
                $best = [$min, $price];
            }
        }
        return $best[1] ?? null;
    }
}

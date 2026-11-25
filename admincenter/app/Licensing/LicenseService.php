<?php
declare(strict_types=1);

namespace Admincenter\Licensing;

use Admincenter\Core\Audit;
use Admincenter\Core\Config;
use Admincenter\Core\Db;
use Admincenter\Core\Mailer;

/**
 * Fachlogik der Lizenzvergabe.
 *
 * Paket   = Produkt + Kunde + Anzahl Lizenzen (seats) + Laufzeit + Edition
 * Lizenz  = ein Schlüssel, gebunden an genau eine E-Mail-Adresse
 * Aktivierung = eine Installation/ein Gerät, das die Lizenz nutzt (Grenze: max_activations je Lizenz)
 */
final class LicenseService
{
    public const EDITIONS = ['INTERN', 'TEST', 'STANDARD', 'BUSINESS'];
    public const SEAT_PRESETS = [1, 5, 10, 25];
    public const LICENSE_STATUS = ['active' => 'Aktiv', 'suspended' => 'Gesperrt', 'revoked' => 'Widerrufen'];
    public const PACKAGE_STATUS = ['active' => 'Aktiv', 'suspended' => 'Gesperrt'];

    public const REASONS = [
        'ok' => 'Lizenz gültig',
        'invalid_request' => 'Unvollständige Anfrage',
        'invalid_key' => 'Lizenzschlüssel unbekannt',
        'email_mismatch' => 'Schlüssel gehört zu einer anderen E-Mail-Adresse',
        'wrong_product' => 'Schlüssel gilt für ein anderes Produkt',
        'license_suspended' => 'Lizenz gesperrt',
        'license_revoked' => 'Lizenz widerrufen',
        'package_suspended' => 'Lizenzpaket gesperrt',
        'not_yet_valid' => 'Lizenz noch nicht gültig',
        'expired' => 'Lizenz abgelaufen',
        'activation_limit' => 'Zu viele Geräte/Installationen für diese Lizenz',
        'rate_limited' => 'Zu viele Fehlversuche, bitte später erneut versuchen',
    ];

    /**
     * Legt ein Paket an und erzeugt für jede angegebene E-Mail einen Schlüssel.
     * @param list<string> $emails
     * @return array{package_id: int, keys: array<string, string>}
     */
    public static function createPackage(
        int $customerId,
        int $productId,
        int $seats,
        array $emails,
        string $edition = 'STANDARD',
        ?string $validFrom = null,
        ?string $validUntil = null,
        int $maxActivations = 3,
        string $note = '',
        array $modules = [],
        ?int $maxUsers = null
    ): array {
        if ($seats < 1 || $seats > 10000) {
            throw new LicenseException('Anzahl Lizenzen muss zwischen 1 und 10000 liegen.');
        }
        if (!in_array($edition, self::EDITIONS, true)) {
            throw new LicenseException('Unbekannte Edition.');
        }
        if ($maxActivations < 1 || $maxActivations > 100) {
            throw new LicenseException('Geräte je Lizenz muss zwischen 1 und 100 liegen.');
        }
        if (Db::value('SELECT id FROM customers WHERE id = ?', [$customerId]) === null) {
            throw new LicenseException('Kunde nicht gefunden.');
        }
        if (Db::value('SELECT id FROM products WHERE id = ? AND active = 1', [$productId]) === null) {
            throw new LicenseException('Produkt nicht gefunden oder inaktiv.');
        }
        $modules = ProductModules::clean($productId, $modules);
        $maxUsers = ProductModules::maxUsers($maxUsers);
        $emails = self::cleanEmails($emails);
        if (count($emails) > $seats) {
            throw new LicenseException(sprintf('%d E-Mail-Adressen, aber nur %d Lizenzen im Paket.', count($emails), $seats));
        }
        $validFrom = self::date($validFrom) ?? gmdate('Y-m-d');
        $validUntil = self::date($validUntil);
        if ($validUntil !== null && $validUntil < $validFrom) {
            throw new LicenseException('Gültig bis liegt vor Gültig ab.');
        }

        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $now = Db::now();
            $packageId = Db::insert('license_packages', [
                'customer_id' => $customerId,
                'product_id' => $productId,
                'seats' => $seats,
                'edition' => $edition,
                'max_activations' => $maxActivations,
                'valid_from' => $validFrom,
                'valid_until' => $validUntil,
                'status' => 'active',
                'note' => $note === '' ? null : $note,
                'modules' => json_encode($modules),
                'max_users' => $maxUsers,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $keys = [];
            foreach ($emails as $email) {
                $keys[$email] = self::insertLicense($packageId, $email);
            }
            Audit::log('lizenzpaket_angelegt', 'license_package', $packageId, sprintf('%d Lizenzen, %d vergeben', $seats, count($keys)));
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return ['package_id' => $packageId, 'keys' => $keys];
    }

    /** Freie Lizenz im Paket an eine E-Mail vergeben. Gibt den Klartext-Schlüssel zurück (nur einmal!). */
    public static function addLicense(int $packageId, string $email): string
    {
        $email = self::cleanEmail($email);
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $pkg = Db::one('SELECT * FROM license_packages WHERE id = ? FOR UPDATE', [$packageId]);
            if ($pkg === null) {
                throw new LicenseException('Paket nicht gefunden.');
            }
            if (self::usedSeats($packageId) >= (int) $pkg['seats']) {
                throw new LicenseException('Alle Lizenzen dieses Pakets sind vergeben. Paket zuerst aufstocken.');
            }
            if (Db::value('SELECT id FROM licenses WHERE package_id = ? AND email = ?', [$packageId, $email]) !== null) {
                throw new LicenseException('Diese E-Mail-Adresse hat in diesem Paket bereits eine Lizenz.');
            }
            $key = self::insertLicense($packageId, $email);
            Audit::log('lizenz_vergeben', 'license_package', $packageId, $email);
            $pdo->commit();
            return $key;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Neuen Schlüssel ausstellen; der alte wird sofort ungültig, Aktivierungen werden gelöscht. */
    public static function reissue(int $licenseId): string
    {
        $lic = self::license($licenseId);
        if ($lic['status'] === 'revoked') {
            throw new LicenseException('Widerrufene Lizenzen können nicht neu ausgestellt werden.');
        }
        $key = LicenseKey::generate();
        Db::update('licenses', $licenseId, [
            'key_hash' => LicenseKey::hash($key),
            'key_hint' => LicenseKey::hint($key),
            'sent_at' => null,
            'updated_at' => Db::now(),
        ]);
        Db::run('DELETE FROM activations WHERE license_id = ?', [$licenseId]);
        Audit::log('lizenz_neu_ausgestellt', 'license', $licenseId, (string) $lic['email']);
        return $key;
    }

    /** E-Mail übertragen: gibt neuen Schlüssel zurück, damit der alte Inhaber die Lizenz nicht weiter nutzt. */
    public static function transfer(int $licenseId, string $newEmail): string
    {
        $lic = self::license($licenseId);
        $newEmail = self::cleanEmail($newEmail);
        if ($newEmail === $lic['email']) {
            throw new LicenseException('Das ist bereits die hinterlegte E-Mail-Adresse.');
        }
        if (Db::value('SELECT id FROM licenses WHERE package_id = ? AND email = ?', [$lic['package_id'], $newEmail]) !== null) {
            throw new LicenseException('Diese E-Mail-Adresse hat in diesem Paket bereits eine Lizenz.');
        }
        Db::update('licenses', $licenseId, ['email' => $newEmail, 'updated_at' => Db::now()]);
        Audit::log('lizenz_uebertragen', 'license', $licenseId, $lic['email'] . ' → ' . $newEmail);
        return self::reissue($licenseId);
    }

    public static function setStatus(int $licenseId, string $status): void
    {
        if (!isset(self::LICENSE_STATUS[$status])) {
            throw new LicenseException('Unbekannter Status.');
        }
        $lic = self::license($licenseId);
        if ($lic['status'] === 'revoked') {
            throw new LicenseException('Widerrufene Lizenzen bleiben widerrufen. Bitte eine neue Lizenz vergeben.');
        }
        Db::update('licenses', $licenseId, ['status' => $status, 'updated_at' => Db::now()]);
        if ($status === 'revoked') {
            Db::run('DELETE FROM activations WHERE license_id = ?', [$licenseId]);
        }
        Audit::log('lizenz_status', 'license', $licenseId, $lic['email'] . ': ' . $status);
    }

    public static function removeActivation(int $activationId): void
    {
        $a = Db::one('SELECT * FROM activations WHERE id = ?', [$activationId]);
        if ($a === null) {
            throw new LicenseException('Aktivierung nicht gefunden.');
        }
        Db::run('DELETE FROM activations WHERE id = ?', [$activationId]);
        Audit::log('aktivierung_entfernt', 'license', (int) $a['license_id'], (string) $a['installation_id']);
    }

    /** Paket ändern: aufstocken/verringern, verlängern, sperren. */
    public static function updatePackage(int $packageId, int $seats, ?string $validUntil, string $status, int $maxActivations, string $note): void
    {
        $pkg = Db::one('SELECT * FROM license_packages WHERE id = ?', [$packageId]);
        if ($pkg === null) {
            throw new LicenseException('Paket nicht gefunden.');
        }
        if (!isset(self::PACKAGE_STATUS[$status])) {
            throw new LicenseException('Unbekannter Status.');
        }
        $used = self::usedSeats($packageId);
        if ($seats < $used) {
            throw new LicenseException(sprintf('Es sind bereits %d Lizenzen vergeben. Zuerst Lizenzen widerrufen.', $used));
        }
        if ($seats < 1 || $seats > 10000 || $maxActivations < 1 || $maxActivations > 100) {
            throw new LicenseException('Ungültige Anzahl.');
        }
        $validUntil = self::date($validUntil);
        if ($validUntil !== null && $validUntil < (string) $pkg['valid_from']) {
            throw new LicenseException('Gültig bis liegt vor Gültig ab.');
        }
        Db::update('license_packages', $packageId, [
            'seats' => $seats,
            'valid_until' => $validUntil,
            'status' => $status,
            'max_activations' => $maxActivations,
            'note' => $note === '' ? null : $note,
            'updated_at' => Db::now(),
        ]);
        $changes = [];
        if ((int) $pkg['seats'] !== $seats) {
            $changes[] = "Lizenzen {$pkg['seats']} → $seats";
        }
        if ($pkg['valid_until'] !== $validUntil) {
            $changes[] = 'gültig bis ' . ($pkg['valid_until'] ?? 'unbefristet') . ' → ' . ($validUntil ?? 'unbefristet');
        }
        if ($pkg['status'] !== $status) {
            $changes[] = "Status {$pkg['status']} → $status";
        }
        Audit::log('lizenzpaket_geaendert', 'license_package', $packageId, implode('; ', $changes));
    }

    /**
     * Module und Benutzeranzahl eines Pakets ändern (ab 1.6.0). Gilt ohne neuen Schlüssel:
     * Die Produkte holen sich die Änderung bei der nächsten Prüfung (spätestens nach token_ttl_hours).
     * @param list<string> $modules
     */
    public static function setModules(int $packageId, array $modules, ?int $maxUsers): void
    {
        $pkg = Db::one('SELECT * FROM license_packages WHERE id = ?', [$packageId]);
        if ($pkg === null) {
            throw new LicenseException('Paket nicht gefunden.');
        }
        $modules = ProductModules::clean((int) $pkg['product_id'], $modules);
        $maxUsers = ProductModules::maxUsers($maxUsers);
        $old = ProductModules::decode($pkg['modules']);
        $oldMax = $pkg['max_users'] === null ? null : (int) $pkg['max_users'];
        if ($old === $modules && $oldMax === $maxUsers) {
            return;
        }
        Db::update('license_packages', $packageId, ['modules' => json_encode($modules), 'max_users' => $maxUsers, 'updated_at' => Db::now()]);
        $changes = [];
        if ($old !== $modules) {
            $add = array_diff($modules, $old);
            $rem = array_diff($old, $modules);
            $changes[] = 'Module' . ($add ? ' +' . implode(', +', $add) : '') . ($rem ? ' −' . implode(', −', $rem) : '');
        }
        if ($oldMax !== $maxUsers) {
            $changes[] = 'Benutzerkonten ' . ($oldMax ?? 'unbegrenzt') . ' → ' . ($maxUsers ?? 'unbegrenzt');
        }
        Audit::log('lizenzpaket_module', 'license_package', $packageId, implode('; ', $changes));
    }

    /** Schlüssel per E-Mail an den Lizenznehmer schicken. */
    public static function sendKey(int $licenseId, string $plainKey): bool
    {
        $row = Db::one(
            'SELECT l.*, p.valid_until, p.edition, pr.name AS product_name, pr.code AS product_code, c.name AS customer_name
             FROM licenses l
             JOIN license_packages p ON p.id = l.package_id
             JOIN products pr ON pr.id = p.product_id
             JOIN customers c ON c.id = p.customer_id
             WHERE l.id = ?',
            [$licenseId]
        );
        if ($row === null || !hash_equals((string) $row['key_hash'], LicenseKey::hash($plainKey))) {
            throw new LicenseException('Schlüssel passt nicht zur Lizenz.');
        }
        $until = $row['valid_until'] ? date('d.m.Y', (int) strtotime((string) $row['valid_until'])) : 'unbefristet';
        $ok = Mailer::sendTemplate((string) $row['email'], 'license_key', [
            'produkt' => (string) $row['product_name'],
            'email' => (string) $row['email'],
            'lizenzschluessel' => LicenseKey::normalize($plainKey),
            'edition' => (string) $row['edition'],
            'gueltig_bis' => $until,
            'kunde' => (string) $row['customer_name'],
        ]);
        if ($ok) {
            Db::update('licenses', $licenseId, ['sent_at' => Db::now()]);
            Audit::log('lizenz_versendet', 'license', $licenseId, (string) $row['email']);
        }
        return $ok;
    }

    /**
     * Prüfung durch ein Produkt (Lizenz-API).
     * Aktiviert die Installation beim ersten Aufruf, sofern die Gerätegrenze es zulässt.
     * @return array{valid: bool, reason: string, message: string, token?: string, expires_at?: string, license?: array<string, mixed>}
     */
    public static function validate(string $productCode, string $email, string $key, string $installationId, string $label = '', string $ip = ''): array
    {
        $productCode = strtoupper(trim($productCode));
        $installationId = trim($installationId);
        if ($productCode === '' || $email === '' || $key === '' || $installationId === '' || strlen($installationId) > 100) {
            return self::fail('invalid_request');
        }
        $normalized = LicenseKey::normalize($key);
        if ($normalized === '') {
            return self::fail('invalid_key');
        }
        $hash = LicenseKey::hash($normalized);

        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $row = Db::one(
                'SELECT l.id, l.email, l.status, l.package_id,
                        p.seats, p.edition, p.max_activations, p.valid_from, p.valid_until, p.status AS package_status,
                        p.modules, p.max_users, pr.modules AS product_modules,
                        pr.code AS product_code, c.name AS customer_name
                 FROM licenses l
                 JOIN license_packages p ON p.id = l.package_id
                 JOIN products pr ON pr.id = p.product_id
                 JOIN customers c ON c.id = p.customer_id
                 WHERE l.key_hash = ?
                 FOR UPDATE',
                [$hash]
            );
            $reason = self::check($row, $productCode, mb_strtolower(trim($email)));
            if ($reason !== 'ok') {
                $pdo->commit();
                return self::fail($reason);
            }
            /** @var array<string, mixed> $row */
            $now = Db::now();
            $existing = Db::one('SELECT id FROM activations WHERE license_id = ? AND installation_id = ?', [$row['id'], $installationId]);
            if ($existing === null) {
                $count = (int) Db::value('SELECT COUNT(*) FROM activations WHERE license_id = ?', [$row['id']]);
                if ($count >= (int) $row['max_activations']) {
                    $pdo->commit();
                    return self::fail('activation_limit');
                }
                Db::insert('activations', [
                    'license_id' => $row['id'],
                    'installation_id' => $installationId,
                    'label' => $label === '' ? null : mb_substr($label, 0, 190),
                    'ip' => $ip === '' ? null : $ip,
                    'first_seen_at' => $now,
                    'last_seen_at' => $now,
                ]);
                Audit::log('lizenz_aktiviert', 'license', (int) $row['id'], $installationId);
            } else {
                Db::run('UPDATE activations SET last_seen_at = ?, ip = ? WHERE id = ?', [$now, $ip === '' ? null : $ip, $existing['id']]);
            }
            Db::run('UPDATE licenses SET last_check_at = ? WHERE id = ?', [$now, $row['id']]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        $iat = time();
        $ttl = max(3600, (int) Config::get('license.token_ttl_hours', 168) * 3600);
        $exp = $iat + $ttl;
        if ($row['valid_until'] !== null) {
            $endOfLicense = (int) strtotime($row['valid_until'] . ' 23:59:59 UTC');
            $exp = min($exp, $endOfLicense);
        }
        $license = [
            'license_id' => (int) $row['id'],
            'product' => $row['product_code'],
            'email' => $row['email'],
            'edition' => $row['edition'],
            'customer' => $row['customer_name'],
            'valid_until' => $row['valid_until'],
        ];
        // Ab 1.6.0: Module und Benutzeranzahl – nur für Produkte mit Modulkatalog
        $catalog = ProductModules::parse($row['product_modules'] ?? null);
        if ($catalog !== []) {
            $license['modules'] = array_values(array_intersect(ProductModules::decode($row['modules'] ?? null), array_keys($catalog)));
            $license['max_users'] = $row['max_users'] === null ? null : (int) $row['max_users'];
        }
        $token = Signer::sign($license + [
            'v' => $catalog !== [] ? 2 : 1,
            'installation_id' => $installationId,
            'iat' => $iat,
            'exp' => $exp,
            'grace_days' => (int) Config::get('license.grace_days', 7),
        ]);
        return [
            'valid' => true,
            'reason' => 'ok',
            'message' => self::REASONS['ok'],
            'token' => $token,
            'expires_at' => gmdate('c', $exp),
            'license' => $license,
        ];
    }

    /** @param array<string, mixed>|null $row */
    private static function check(?array $row, string $productCode, string $email): string
    {
        if ($row === null) {
            return 'invalid_key';
        }
        if (!hash_equals((string) $row['email'], $email)) {
            return 'email_mismatch';
        }
        if ($row['product_code'] !== $productCode) {
            return 'wrong_product';
        }
        if ($row['status'] === 'revoked') {
            return 'license_revoked';
        }
        if ($row['status'] !== 'active') {
            return 'license_suspended';
        }
        if ($row['package_status'] !== 'active') {
            return 'package_suspended';
        }
        $today = (new \DateTimeImmutable('now', new \DateTimeZone((string) Config::get('timezone', 'Europe/Vienna'))))->format('Y-m-d');
        if ((string) $row['valid_from'] > $today) {
            return 'not_yet_valid';
        }
        if ($row['valid_until'] !== null && (string) $row['valid_until'] < $today) {
            return 'expired';
        }
        return 'ok';
    }

    /** @return array{valid: false, reason: string, message: string} */
    public static function fail(string $reason): array
    {
        return ['valid' => false, 'reason' => $reason, 'message' => self::REASONS[$reason] ?? $reason];
    }

    public static function usedSeats(int $packageId): int
    {
        return (int) Db::value("SELECT COUNT(*) FROM licenses WHERE package_id = ? AND status <> 'revoked'", [$packageId]);
    }

    /** @return array<string, mixed> */
    public static function license(int $id): array
    {
        $lic = Db::one('SELECT * FROM licenses WHERE id = ?', [$id]);
        if ($lic === null) {
            throw new LicenseException('Lizenz nicht gefunden.');
        }
        return $lic;
    }

    private static function insertLicense(int $packageId, string $email): string
    {
        $key = LicenseKey::generate();
        $now = Db::now();
        Db::insert('licenses', [
            'package_id' => $packageId,
            'email' => $email,
            'key_hash' => LicenseKey::hash($key),
            'key_hint' => LicenseKey::hint($key),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return $key;
    }

    public static function cleanEmail(string $email): string
    {
        $email = mb_strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
            throw new LicenseException("Ungültige E-Mail-Adresse: $email");
        }
        return $email;
    }

    /** @param list<string> $emails @return list<string> */
    public static function cleanEmails(array $emails): array
    {
        $out = [];
        foreach ($emails as $e) {
            if (trim($e) === '') {
                continue;
            }
            $c = self::cleanEmail($e);
            if (in_array($c, $out, true)) {
                throw new LicenseException("E-Mail-Adresse doppelt: $c");
            }
            $out[] = $c;
        }
        return $out;
    }

    /** Eingabe aus Textfeld: eine Adresse pro Zeile, Komma oder Strichpunkt. @return list<string> */
    public static function parseEmailList(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', $text) ?: []), static fn ($s) => $s !== ''));
    }

    private static function date(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($d === false || $d->format('Y-m-d') !== $value) {
            throw new LicenseException("Ungültiges Datum: $value");
        }
        return $value;
    }
}

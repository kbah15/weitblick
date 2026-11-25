<?php
declare(strict_types=1);

namespace Admincenter\Updates;

use Admincenter\Core\Audit;
use Admincenter\Core\Config;
use Admincenter\Core\Db;
use Admincenter\Core\Mailer;
use Admincenter\Licensing\Signer;

/**
 * Updates für installierte WEITBLICK-Produkte (ab 1.8.0).
 *
 * Ablauf einer Version (Release):
 *   Entwurf      – nur im Admincenter sichtbar, ZIP und Text können noch geändert werden
 *   Angekündigt  – Installationen sehen „Update X kommt (am …)“, Download noch nicht möglich
 *   Freigegeben  – Installationen bekommen das Update angeboten und können es herunterladen
 *                  (Angekündigt mit „verfügbar ab“ wird zu diesem Zeitpunkt von selbst freigegeben)
 *   Zurückgezogen – wird nicht mehr angeboten
 *
 * Die Installationen melden sich mit ihrer Lizenzbescheinigung (Token) – kein zusätzlicher Schlüssel.
 * Jede Version wird mit dem Lizenz-Signaturschlüssel signiert (Produkt, Version, SHA-256, Größe),
 * das Produkt prüft das mit dem öffentlichen Schlüssel, den es schon hat.
 */
final class UpdateService
{
    public const STATUS = [
        'draft' => 'Entwurf',
        'announced' => 'Angekündigt',
        'released' => 'Freigegeben',
        'withdrawn' => 'Zurückgezogen',
    ];
    public const KINDS = ['korrektur' => 'Korrektur', 'funktion' => 'Neue Funktion', 'haupt' => 'Hauptversion'];
    public const PRIORITIES = ['normal' => 'Normal', 'wichtig' => 'Wichtig', 'sicherheit' => 'Sicherheitsupdate'];
    public const INSTALL_STATUS = [
        'notified' => 'Angeboten',
        'downloaded' => 'Heruntergeladen',
        'installed' => 'Installiert',
        'failed' => 'Fehlgeschlagen',
    ];
    /** So oft sollen Installationen nachfragen (Stunden). */
    public const CHECK_HOURS = 6;
    public const MAX_NOTES = 20000;

    public static function dir(): string
    {
        $dir = (string) Config::get('updates.dir', '');
        return $dir !== '' ? rtrim($dir, '/') : AC_ROOT . '/storage/releases';
    }

    public static function inboxDir(): string
    {
        return self::dir() . '/eingang';
    }

    /** Erlaubt: 1.4.0, 1.4.0-test.1 (wie im Änderungsprotokoll aller WEITBLICK-Produkte). */
    public static function validVersion(string $v): bool
    {
        return (bool) preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}(-test\.\d{1,4})?$/', $v);
    }

    public static function isTestVersion(string $v): bool
    {
        return str_contains($v, '-test.');
    }

    /** -1, 0, 1. 1.4.0-test.1 liegt vor 1.4.0. Unbekannte/leere Versionen gelten als 0.0.0. */
    public static function compare(string $a, string $b): int
    {
        $a = self::validVersion($a) ? $a : '0.0.0';
        $b = self::validVersion($b) ? $b : '0.0.0';
        return version_compare(str_replace('-test.', '-dev', $a), str_replace('-test.', '-dev', $b));
    }

    // ------------------------------------------------------------------ Verwaltung

    /**
     * Neue Version anlegen (Entwurf).
     * @param array<string, mixed> $in product_id, version, kind, title, notes, priority, min_version, auto_install, rollout_percent, available_at
     * @param string|null $zipPath Pfad zur hochgeladenen ZIP-Datei (wird verschoben bzw. kopiert)
     */
    public static function create(array $in, ?string $zipPath, ?int $userId = null, bool $moveFile = true): int
    {
        $data = self::clean($in, null);
        $productId = (int) $data['product_id'];
        if (Db::value('SELECT id FROM releases WHERE product_id = ? AND version = ?', [$productId, $data['version']]) !== null) {
            throw new UpdateException('Diese Version gibt es für das Produkt schon.');
        }
        if ($zipPath === null) {
            throw new UpdateException('Bitte die ZIP-Datei des Updates hochladen oder aus dem Eingang wählen.');
        }
        $now = Db::now();
        $id = Db::insert('releases', $data + [
            'status' => 'draft',
            'created_by' => $userId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        try {
            self::attachFile($id, $zipPath, $moveFile);
        } catch (\Throwable $e) {
            Db::run('DELETE FROM releases WHERE id = ?', [$id]);
            throw $e;
        }
        Audit::log('update_angelegt', 'release', $id, self::label($id));
        return $id;
    }

    /** @param array<string, mixed> $in */
    public static function update(int $id, array $in): void
    {
        $r = self::get($id);
        $data = self::clean($in + ['product_id' => $r['product_id']], $r);
        unset($data['product_id']);
        if ($r['status'] !== 'draft') {
            // Nach der Ankündigung bleibt die Versionsnummer fix
            unset($data['version']);
        } elseif ($data['version'] !== $r['version']
            && Db::value('SELECT id FROM releases WHERE product_id = ? AND version = ? AND id <> ?', [$r['product_id'], $data['version'], $id]) !== null) {
            throw new UpdateException('Diese Version gibt es für das Produkt schon.');
        }
        Db::update('releases', $id, $data + ['updated_at' => Db::now()]);
        Audit::log('update_geaendert', 'release', $id, self::label($id));
    }

    /** ZIP tauschen – nur im Entwurf, danach haben Installationen die Prüfsumme schon gesehen. */
    public static function replaceFile(int $id, string $zipPath, bool $move = true): void
    {
        $r = self::get($id);
        if ($r['status'] !== 'draft') {
            throw new UpdateException('Die Datei kann nur im Entwurf getauscht werden. Für Änderungen bitte eine neue Version anlegen.');
        }
        self::attachFile($id, $zipPath, $move);
        Audit::log('update_datei', 'release', $id, self::label($id));
    }

    private static function attachFile(int $id, string $src, bool $move): void
    {
        if (!is_file($src) || filesize($src) === 0) {
            throw new UpdateException('Die Datei fehlt oder ist leer.');
        }
        $fh = fopen($src, 'rb');
        $magic = $fh ? (string) fread($fh, 4) : '';
        if ($fh) {
            fclose($fh);
        }
        if ($magic !== "PK\x03\x04") {
            throw new UpdateException('Das ist keine ZIP-Datei.');
        }
        if (class_exists(\ZipArchive::class)) {
            $zip = new \ZipArchive();
            if ($zip->open($src) !== true || $zip->numFiles === 0) {
                throw new UpdateException('Die ZIP-Datei ist beschädigt oder leer.');
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (str_contains($name, '..') || str_starts_with($name, '/') || str_contains($name, '\\') || preg_match('/^[A-Za-z]:/', $name)) {
                    $zip->close();
                    throw new UpdateException('Die ZIP-Datei enthält unzulässige Pfade: ' . $name);
                }
            }
            $zip->close();
        }
        $r = self::get($id);
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
            throw new UpdateException('Ordner storage/releases kann nicht angelegt werden.');
        }
        $code = strtolower((string) Db::value('SELECT code FROM products WHERE id = ?', [$r['product_id']]));
        $name = preg_replace('/[^a-z0-9._-]/', '', $code . '-' . $r['version']) . '-' . bin2hex(random_bytes(4)) . '.zip';
        $target = $dir . '/' . $name;
        $ok = $move ? (@rename($src, $target) || (is_uploaded_file($src) && @move_uploaded_file($src, $target))) : @copy($src, $target);
        if (!$ok) {
            throw new UpdateException('Die Datei konnte nicht gespeichert werden (Schreibrechte von storage/releases prüfen).');
        }
        $old = $r['file_name'] ? $dir . '/' . basename((string) $r['file_name']) : null;
        Db::update('releases', $id, [
            'file_name' => $name,
            'file_size' => filesize($target),
            'file_sha256' => hash_file('sha256', $target),
            'updated_at' => Db::now(),
        ]);
        if ($old !== null && $old !== $target && is_file($old)) {
            @unlink($old);
        }
    }

    /**
     * @param array<string, mixed> $in
     * @param array<string, mixed>|null $current
     * @return array<string, mixed>
     */
    private static function clean(array $in, ?array $current): array
    {
        $s = static fn (string $k): string => trim(is_scalar($in[$k] ?? null) ? (string) $in[$k] : '');
        $productId = (int) ($in['product_id'] ?? 0);
        if (Db::value('SELECT id FROM products WHERE id = ?', [$productId]) === null) {
            throw new UpdateException('Bitte ein Produkt wählen.');
        }
        $version = $s('version');
        if (!self::validVersion($version)) {
            throw new UpdateException('Version bitte als HAUPT.NEBEN.KORREKTUR angeben, z. B. 1.4.0 oder 1.4.0-test.1.');
        }
        $title = mb_substr($s('title'), 0, 190);
        if ($title === '') {
            throw new UpdateException('Bitte einen Titel angeben, z. B. „Neue Funktion: Unterweisungen“.');
        }
        $notes = $s('notes');
        if (mb_strlen($notes) > self::MAX_NOTES) {
            throw new UpdateException('Die Änderungen sind zu lang.');
        }
        $kind = $s('kind') ?: 'funktion';
        $priority = $s('priority') ?: 'normal';
        if (!isset(self::KINDS[$kind]) || !isset(self::PRIORITIES[$priority])) {
            throw new UpdateException('Unbekannte Art oder Dringlichkeit.');
        }
        $min = $s('min_version');
        if ($min !== '' && !self::validVersion($min)) {
            throw new UpdateException('Mindestversion bitte als HAUPT.NEBEN.KORREKTUR angeben oder leer lassen.');
        }
        if ($min !== '' && self::compare($min, $version) >= 0) {
            throw new UpdateException('Die Mindestversion muss kleiner als die neue Version sein.');
        }
        $pct = $s('rollout_percent');
        $pct = $pct === '' ? 100 : (int) $pct;
        if ($pct < 1 || $pct > 100) {
            throw new UpdateException('Verteilung bitte zwischen 1 und 100 % angeben.');
        }
        $avail = $s('available_at');
        $availUtc = null;
        if ($avail !== '') {
            try {
                $local = new \DateTimeImmutable(str_replace('T', ' ', $avail), new \DateTimeZone((string) Config::get('timezone', 'Europe/Vienna')));
            } catch (\Exception) {
                throw new UpdateException('„Verfügbar ab“ ist kein gültiges Datum.');
            }
            $availUtc = $local->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
        return [
            'product_id' => $productId,
            'version' => $version,
            'kind' => $kind,
            'title' => $title,
            'notes' => $notes === '' ? null : $notes,
            'priority' => $priority,
            'min_version' => $min === '' ? null : $min,
            'auto_install' => !empty($in['auto_install']) ? 1 : 0,
            'rollout_percent' => $pct,
            'available_at' => $availUtc,
        ];
    }

    /** Ankündigen: Installationen sehen das Update, laden kann man es erst nach der Freigabe. */
    public static function announce(int $id): void
    {
        $r = self::get($id);
        if (!in_array($r['status'], ['draft', 'withdrawn'], true)) {
            throw new UpdateException('Nur Entwürfe oder zurückgezogene Versionen können angekündigt werden.');
        }
        self::requireFile($r);
        Db::update('releases', $id, ['status' => 'announced', 'announced_at' => Db::now(), 'withdrawn_at' => null, 'updated_at' => Db::now()]);
        Audit::log('update_angekuendigt', 'release', $id, self::label($id) . ($r['available_at'] ? ' · verfügbar ab ' . $r['available_at'] . ' UTC' : ''));
    }

    /** Freigeben: ab sofort an alle Installationen (bzw. den eingestellten Anteil) ausliefern. */
    public static function release(int $id): void
    {
        $r = self::get($id);
        if ($r['status'] === 'released') {
            return;
        }
        self::requireFile($r);
        $now = Db::now();
        Db::update('releases', $id, [
            'status' => 'released',
            'announced_at' => $r['announced_at'] ?? $now,
            'released_at' => $now,
            // Früher freigegeben als geplant: geplanter Zeitpunkt gilt nicht mehr
            'available_at' => $r['available_at'] !== null && $r['available_at'] > $now ? null : $r['available_at'],
            'withdrawn_at' => null,
            'updated_at' => $now,
        ]);
        Audit::log('update_freigegeben', 'release', $id, self::label($id) . ' · ' . $r['rollout_percent'] . ' %');
    }

    public static function withdraw(int $id): void
    {
        $r = self::get($id);
        if (!in_array($r['status'], ['announced', 'released'], true)) {
            throw new UpdateException('Nur angekündigte oder freigegebene Versionen können zurückgezogen werden.');
        }
        Db::update('releases', $id, ['status' => 'withdrawn', 'withdrawn_at' => Db::now(), 'updated_at' => Db::now()]);
        Audit::log('update_zurueckgezogen', 'release', $id, self::label($id));
    }

    /** Nur Entwürfe dürfen gelöscht werden; die Datei wird mit gelöscht. */
    public static function delete(int $id): void
    {
        $r = self::get($id);
        if ($r['status'] !== 'draft') {
            throw new UpdateException('Nur Entwürfe können gelöscht werden. Sonst bitte zurückziehen.');
        }
        $label = self::label($id);
        Db::run('DELETE FROM releases WHERE id = ?', [$id]);
        if ($r['file_name']) {
            @unlink(self::dir() . '/' . basename((string) $r['file_name']));
        }
        Audit::log('update_geloescht', 'release', $id, $label);
    }

    /** @param array<string, mixed> $r */
    private static function requireFile(array $r): void
    {
        if (!$r['file_name'] || !is_file(self::dir() . '/' . basename((string) $r['file_name']))) {
            throw new UpdateException('Die ZIP-Datei dieser Version fehlt in storage/releases.');
        }
    }

    /** Status, wie ihn die Installationen sehen: Angekündigt mit erreichtem „verfügbar ab“ gilt als freigegeben. */
    public static function effectiveStatus(array $r, ?int $now = null): string
    {
        $now ??= time();
        if ($r['status'] === 'announced' && $r['available_at'] !== null && strtotime($r['available_at'] . ' UTC') <= $now) {
            return 'released';
        }
        return (string) $r['status'];
    }

    /** @return array<string, mixed> */
    public static function get(int $id): array
    {
        $r = Db::one(
            'SELECT r.*, p.code AS product_code, p.name AS product_name FROM releases r JOIN products p ON p.id = r.product_id WHERE r.id = ?',
            [$id]
        );
        if ($r === null) {
            throw new UpdateException('Update nicht gefunden.');
        }
        return $r;
    }

    public static function label(int $id): string
    {
        $r = Db::one('SELECT r.version, p.name FROM releases r JOIN products p ON p.id = r.product_id WHERE r.id = ?', [$id]);
        return $r ? $r['name'] . ' ' . $r['version'] : '#' . $id;
    }

    /** Liegt die Installation im freigegebenen Anteil? Gleiche Installation landet immer im gleichen Topf. */
    public static function inRollout(array $r, string $installationId): bool
    {
        $pct = (int) $r['rollout_percent'];
        if ($pct >= 100) {
            return true;
        }
        $bucket = hexdec(substr(hash('sha256', $r['id'] . '|' . $installationId), 0, 8)) % 100;
        return $bucket < $pct;
    }

    /** Signierte Beschreibung der Datei – das Produkt prüft sie mit dem öffentlichen Schlüssel. */
    public static function manifest(array $r): string
    {
        return Signer::sign([
            'type' => 'weitblick-release',
            'release_id' => (int) $r['id'],
            'product' => (string) $r['product_code'],
            'version' => (string) $r['version'],
            'sha256' => (string) $r['file_sha256'],
            'size' => (int) $r['file_size'],
        ]);
    }

    // ------------------------------------------------------------------ Installationen

    /**
     * Was bekommt diese Installation angeboten?
     * @param array<string, mixed> $lic geprüfte Bescheinigung (product, edition, installation_id …)
     * @return array{update: array<string, mixed>|null, announcement: array<string, mixed>|null, blocked: array<string, mixed>|null}
     */
    public static function offer(array $lic, string $current, ?int $now = null): array
    {
        $product = (string) $lic['product'];
        $installation = (string) $lic['installation_id'];
        $testsAllowed = in_array((string) ($lic['edition'] ?? ''), ['TEST', 'INTERN'], true);
        $rows = Db::all(
            "SELECT r.*, p.code AS product_code, p.name AS product_name FROM releases r JOIN products p ON p.id = r.product_id
             WHERE p.code = ? AND r.status IN ('announced', 'released')",
            [$product]
        );
        $update = null;
        $announcement = null;
        $blocked = null;
        foreach ($rows as $r) {
            $v = (string) $r['version'];
            if (self::compare($v, $current) <= 0 || (self::isTestVersion($v) && !$testsAllowed)) {
                continue;
            }
            $status = self::effectiveStatus($r, $now);
            if ($status === 'released' && self::inRollout($r, $installation)) {
                if ($r['min_version'] !== null && self::compare($current, (string) $r['min_version']) < 0) {
                    if ($blocked === null || self::compare($v, (string) $blocked['version']) > 0) {
                        $blocked = $r;
                    }
                    continue;
                }
                if ($update === null || self::compare($v, (string) $update['version']) > 0) {
                    $update = $r;
                }
            } elseif ($announcement === null || self::compare($v, (string) $announcement['version']) > 0) {
                // angekündigt oder noch nicht im eigenen Verteilungs-Anteil
                $announcement = $r;
            }
        }
        if ($announcement !== null && $update !== null && self::compare((string) $announcement['version'], (string) $update['version']) <= 0) {
            $announcement = null;
        }
        if ($blocked !== null && $update !== null && self::compare((string) $blocked['version'], (string) $update['version']) <= 0) {
            $blocked = null;
        }
        return [
            'update' => $update ? self::publicRelease($update, true) : null,
            'announcement' => $announcement ? self::publicRelease($announcement, false) : null,
            'blocked' => $blocked ? self::publicRelease($blocked, false) + ['min_version' => $blocked['min_version']] : null,
        ];
    }

    /** @return array<string, mixed> */
    private static function publicRelease(array $r, bool $withFile): array
    {
        $out = [
            'release_id' => (int) $r['id'],
            'version' => (string) $r['version'],
            'title' => (string) $r['title'],
            'notes' => (string) ($r['notes'] ?? ''),
            'kind' => (string) $r['kind'],
            'priority' => (string) $r['priority'],
            'available_at' => $r['available_at'] !== null ? gmdate('c', (int) strtotime($r['available_at'] . ' UTC')) : null,
        ];
        if ($withFile) {
            $out += [
                'auto_install' => (bool) $r['auto_install'],
                'size' => (int) $r['file_size'],
                'sha256' => (string) $r['file_sha256'],
                'manifest' => self::manifest($r),
                'released_at' => gmdate('c', (int) strtotime(($r['released_at'] ?? $r['available_at']) . ' UTC')),
            ];
        }
        return $out;
    }

    /**
     * Bescheinigung einer Installation prüfen (Signatur, Ablauf inkl. Kulanz, Lizenz und Gerät noch aktiv).
     * @return array<string, mixed>|null
     */
    public static function authenticate(string $token): ?array
    {
        $p = Signer::verify(trim($token), Signer::publicKey());
        if ($p === null || !isset($p['license_id'], $p['product'], $p['installation_id'], $p['exp'])) {
            return null;
        }
        $grace = (int) ($p['grace_days'] ?? 0) * 86400;
        if ((int) $p['exp'] + $grace < time()) {
            return null;
        }
        $row = Db::one(
            "SELECT l.status, p.status AS package_status, pr.code
             FROM licenses l JOIN license_packages p ON p.id = l.package_id JOIN products pr ON pr.id = p.product_id
             JOIN activations a ON a.license_id = l.id AND a.installation_id = ?
             WHERE l.id = ?",
            [(string) $p['installation_id'], (int) $p['license_id']]
        );
        if ($row === null || $row['status'] !== 'active' || $row['package_status'] !== 'active' || $row['code'] !== $p['product']) {
            return null;
        }
        return $p;
    }

    /** Gemeldete Version einer Installation merken (bei Lizenzprüfung und Update-Abfrage). */
    public static function seen(int $licenseId, string $installationId, string $version): void
    {
        if (!self::validVersion($version)) {
            return;
        }
        Db::run(
            'UPDATE activations SET version = ?, version_seen_at = ? WHERE license_id = ? AND installation_id = ?',
            [$version, Db::now(), $licenseId, $installationId]
        );
    }

    /** Rückmeldung einer Installation zu einer Version. */
    public static function track(int $releaseId, array $lic, string $status, string $fromVersion = '', string $message = ''): void
    {
        if (!isset(self::INSTALL_STATUS[$status])) {
            throw new UpdateException('Unbekannter Status.');
        }
        $now = Db::now();
        $existing = Db::one(
            'SELECT id, status FROM release_installs WHERE release_id = ? AND license_id = ? AND installation_id = ?',
            [$releaseId, (int) $lic['license_id'], (string) $lic['installation_id']]
        );
        // "Angeboten" überschreibt keinen späteren Stand
        if ($existing !== null && $status === 'notified') {
            return;
        }
        $data = [
            'status' => $status,
            'message' => $message === '' ? null : mb_substr($message, 0, 500),
            'updated_at' => $now,
        ];
        if ($fromVersion !== '' && self::validVersion($fromVersion)) {
            $data['from_version'] = $fromVersion;
        }
        if ($existing === null) {
            Db::insert('release_installs', $data + [
                'release_id' => $releaseId,
                'license_id' => (int) $lic['license_id'],
                'installation_id' => (string) $lic['installation_id'],
                'created_at' => $now,
            ]);
        } else {
            Db::update('release_installs', (int) $existing['id'], $data);
        }
        if ($status === 'failed') {
            Audit::log('update_fehlgeschlagen', 'release', $releaseId, $lic['installation_id'] . ': ' . mb_substr($message, 0, 200));
        }
    }

    // ------------------------------------------------------------------ Übersicht

    /**
     * Alle Installationen eines Produkts mit Version und Stand zu einer Version.
     * @return list<array<string, mixed>>
     */
    public static function installations(int $productId, ?int $releaseId = null): array
    {
        return Db::all(
            'SELECT a.id, a.installation_id, a.label, a.version, a.version_seen_at, a.last_seen_at, l.id AS license_id, l.email, l.status AS license_status,
                    c.id AS customer_id, c.name AS customer_name, p.edition,
                    ri.status AS install_status, ri.message AS install_message, ri.updated_at AS install_at
             FROM activations a
             JOIN licenses l ON l.id = a.license_id
             JOIN license_packages p ON p.id = l.package_id
             JOIN customers c ON c.id = p.customer_id
             LEFT JOIN release_installs ri ON ri.release_id = ? AND ri.license_id = l.id AND ri.installation_id = a.installation_id
             WHERE p.product_id = ?
             ORDER BY c.name, a.label, a.installation_id',
            [$releaseId ?? 0, $productId]
        );
    }

    /** @return array<string, int> Zahl der Installationen je Version, neueste zuerst; '' = noch nicht gemeldet */
    public static function versionSpread(int $productId): array
    {
        $rows = Db::all(
            'SELECT COALESCE(a.version, \'\') AS version, COUNT(*) AS n FROM activations a
             JOIN licenses l ON l.id = a.license_id JOIN license_packages p ON p.id = l.package_id
             WHERE p.product_id = ? GROUP BY COALESCE(a.version, \'\')',
            [$productId]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r['version']] = (int) $r['n'];
        }
        uksort($out, static fn ($a, $b) => self::compare((string) $b, (string) $a));
        return $out;
    }

    /** @return array<string, int> notified/downloaded/installed/failed */
    public static function counts(int $releaseId): array
    {
        $out = array_fill_keys(array_keys(self::INSTALL_STATUS), 0);
        foreach (Db::all('SELECT status, COUNT(*) AS n FROM release_installs WHERE release_id = ? GROUP BY status', [$releaseId]) as $r) {
            $out[(string) $r['status']] = (int) $r['n'];
        }
        return $out;
    }

    // ------------------------------------------------------------------ E-Mail an Lizenznehmer

    /**
     * Empfänger der Ankündigung: alle aktiven Lizenzen des Produkts in aktiven, gültigen Paketen.
     * @return list<array{email: string, customer: string}>
     */
    public static function recipients(int $releaseId): array
    {
        $r = self::get($releaseId);
        $testOnly = self::isTestVersion((string) $r['version']);
        $rows = Db::all(
            "SELECT DISTINCT l.email, c.name AS customer FROM licenses l
             JOIN license_packages p ON p.id = l.package_id JOIN customers c ON c.id = p.customer_id
             WHERE p.product_id = ? AND l.status = 'active' AND p.status = 'active'
               AND (p.valid_until IS NULL OR p.valid_until >= CURDATE())" . ($testOnly ? " AND p.edition IN ('TEST', 'INTERN')" : '') . '
             ORDER BY l.email',
            [(int) $r['product_id']]
        );
        $seen = [];
        $out = [];
        foreach ($rows as $row) {
            $e = (string) $row['email'];
            if (!isset($seen[$e])) {
                $seen[$e] = true;
                $out[] = ['email' => $e, 'customer' => (string) $row['customer']];
            }
        }
        return $out;
    }

    /** @return array{sent: int, failed: int} */
    public static function sendAnnouncement(int $releaseId): array
    {
        $r = self::get($releaseId);
        if (!in_array($r['status'], ['announced', 'released'], true)) {
            throw new UpdateException('Erst ankündigen oder freigeben, dann die E-Mail senden.');
        }
        $vars = self::mailVars($r);
        $sent = 0;
        $failed = 0;
        foreach (self::recipients($releaseId) as $rc) {
            $ok = Mailer::sendTemplate($rc['email'], 'update_announce', $vars + ['kunde' => $rc['customer']]);
            $ok ? $sent++ : $failed++;
        }
        Db::update('releases', $releaseId, ['mail_sent_at' => Db::now(), 'mail_count' => $sent, 'updated_at' => Db::now()]);
        Audit::log('update_mail', 'release', $releaseId, self::label($releaseId) . ": $sent gesendet" . ($failed ? ", $failed fehlgeschlagen" : ''));
        return ['sent' => $sent, 'failed' => $failed];
    }

    /** @return array<string, string> */
    public static function mailVars(array $r): array
    {
        $status = self::effectiveStatus($r);
        if ($status === 'released') {
            $when = 'ab sofort';
        } elseif ($r['available_at'] !== null) {
            $when = 'ab ' . date('d.m.Y, H:i', (int) strtotime($r['available_at'] . ' UTC')) . ' Uhr';
        } else {
            $when = 'in Kürze';
        }
        return [
            'produkt' => (string) $r['product_name'],
            'version' => (string) $r['version'],
            'titel' => (string) $r['title'],
            'aenderungen' => (string) ($r['notes'] ?? ''),
            'verfuegbar' => $when,
            'art' => self::KINDS[$r['kind']] ?? (string) $r['kind'],
            'dringlichkeit' => self::PRIORITIES[$r['priority']] ?? (string) $r['priority'],
        ];
    }
}

<?php
declare(strict_types=1);

/**
 * WEITBLICK Update-Client für PHP-Produkte (SafetyHub, ELINA, LOGIG-PRO …), ab Admincenter 1.8.0.
 * Eine Datei, keine Abhängigkeiten außer ext-sodium, ext-curl und ext-zip (bei World4You vorhanden).
 * Arbeitet mit WeitblickLicense zusammen: angemeldet wird mit der gespeicherten Lizenzbescheinigung.
 *
 *   $upd = new WeitblickUpdate(
 *       'https://weitblick.at/admincenter/public/index.php?r=', // wie bei WeitblickLicense
 *       'SAFETYHUB',
 *       'x8/uydLTnGMP4T1nk…',                    // öffentlicher Schlüssel (System & Update)
 *       __DIR__ . '/storage/license.json',       // Bescheinigung von WeitblickLicense
 *       APP_VERSION,                             // installierte Version, z. B. '1.3.0'
 *       __DIR__                                  // Programmordner, in den das Update kommt
 *   );
 *
 *   $info = $upd->check();                       // höchstens alle 6 Stunden online, sonst aus dem Zwischenspeicher
 *   if ($info['announcement']) { … Hinweis „Update 1.4.0 kommt am …“ … }
 *   if ($info['update'])       { … Hinweis + Knopf „Jetzt aktualisieren“ (nur für Administratoren) … }
 *   $result = $upd->install();                   // lädt, prüft Signatur + Prüfsumme, sichert, spielt ein, meldet zurück
 *   $upd->runAuto();                             // für den Cronjob: installiert nur, wenn im Admincenter erlaubt
 *
 * Nicht überschrieben werden: config/, storage/ und alles in $keep. Dateien, die es in der neuen
 * Version nicht mehr gibt, bleiben liegen. Vor dem Einspielen wird jede ersetzte Datei in
 * storage/updates/backup-<alte Version>-<Zeit>.zip gesichert; schlägt etwas fehl, wird sie zurückgeschrieben.
 * Während des Einspielens liegt storage/updates/wartung – das Produkt kann dann eine Wartungsseite zeigen
 * (WeitblickUpdate::inMaintenance($stateDir)). Datenbankänderungen macht das Produkt wie gewohnt beim nächsten Aufruf.
 */
final class WeitblickUpdate
{
    private string $stateDir;

    /** @param list<string> $keep Pfade relativ zum Programmordner, die nie überschrieben werden */
    public function __construct(
        private string $baseUrl,
        private string $productCode,
        private string $publicKeyB64,
        private string $licenseCacheFile,
        private string $currentVersion,
        private string $appRoot,
        private array $keep = ['config/', 'storage/', '.env', '.htaccess.local'],
        ?string $stateDir = null,
        private int $timeoutSeconds = 15
    ) {
        $this->stateDir = rtrim($stateDir ?? dirname($licenseCacheFile) . '/updates', '/');
        $this->appRoot = rtrim($appRoot, '/');
    }

    /**
     * Gibt es ein Update oder eine Ankündigung?
     * @return array{ok: bool, reason?: string, update: array<string, mixed>|null, announcement: array<string, mixed>|null, blocked: array<string, mixed>|null, checked_at?: int, offline?: bool}
     */
    public function check(bool $force = false): array
    {
        $state = $this->state();
        $fresh = $state !== null && ($state['current'] ?? '') === $this->currentVersion
            && (int) ($state['checked_at'] ?? 0) + (int) ($state['check_again_hours'] ?? 6) * 3600 > time();
        if (!$force && $fresh) {
            return $state;
        }
        $token = $this->token();
        if ($token === null) {
            return ['ok' => false, 'reason' => 'no_license', 'update' => null, 'announcement' => null, 'blocked' => null];
        }
        [$status, $data] = $this->postJson('/api/v1/updates/check', ['token' => $token, 'version' => $this->currentVersion]);
        if ($status !== 200 || !is_array($data)) {
            // Nicht erreichbar oder abgelehnt: letzten Stand weiter zeigen
            $out = $state ?? ['update' => null, 'announcement' => null, 'blocked' => null];
            return ['ok' => false, 'reason' => (string) ($data['error'] ?? 'unreachable'), 'offline' => true] + $out;
        }
        $state = [
            'ok' => true,
            'current' => $this->currentVersion,
            'update' => is_array($data['update'] ?? null) ? $data['update'] : null,
            'announcement' => is_array($data['announcement'] ?? null) ? $data['announcement'] : null,
            'blocked' => is_array($data['blocked'] ?? null) ? $data['blocked'] : null,
            'check_again_hours' => max(1, (int) ($data['check_again_hours'] ?? 6)),
            'checked_at' => time(),
        ];
        $this->writeState($state);
        return $state;
    }

    /** Letzter bekannter Stand ohne Netz – z. B. für den Hinweis im Kopf jeder Seite. */
    public function cached(): ?array
    {
        $s = $this->state();
        return $s !== null && ($s['current'] ?? '') === $this->currentVersion ? $s : null;
    }

    /** Für den Cronjob: prüfen und nur installieren, wenn das Update „automatisch installieren“ erlaubt. */
    public function runAuto(): array
    {
        $info = $this->check(true);
        if (empty($info['update']) || empty($info['update']['auto_install'])) {
            return ['ok' => true, 'installed' => false, 'message' => 'Kein automatisches Update fällig.'];
        }
        return $this->install($info['update']);
    }

    /**
     * Update herunterladen, prüfen und einspielen.
     * @param array<string, mixed>|null $update Eintrag aus check()['update']; null = jetzt nachsehen
     * @return array{ok: bool, installed: bool, message: string, version?: string, backup?: string}
     */
    public function install(?array $update = null): array
    {
        $update ??= $this->check(true)['update'] ?? null;
        if (!is_array($update)) {
            return ['ok' => true, 'installed' => false, 'message' => 'Kein Update verfügbar.'];
        }
        if (!class_exists(ZipArchive::class)) {
            return ['ok' => false, 'installed' => false, 'message' => 'PHP-Erweiterung zip fehlt.'];
        }
        $releaseId = (int) $update['release_id'];
        $version = (string) $update['version'];
        if (!is_dir($this->stateDir) && !@mkdir($this->stateDir, 0750, true)) {
            return ['ok' => false, 'installed' => false, 'message' => 'Ordner ' . $this->stateDir . ' kann nicht angelegt werden.'];
        }
        $lock = fopen($this->stateDir . '/update.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return ['ok' => false, 'installed' => false, 'message' => 'Es läuft bereits ein Update.'];
        }
        try {
            // 1. Signierte Beschreibung prüfen
            $m = $this->verify((string) ($update['manifest'] ?? ''));
            if ($m === null || ($m['type'] ?? '') !== 'weitblick-release' || $m['product'] !== $this->productCode
                || $m['version'] !== $version || (int) $m['release_id'] !== $releaseId) {
                return $this->fail($releaseId, 'Signatur des Updates ungültig – Update nicht eingespielt.');
            }
            // 2. Herunterladen und Prüfsumme vergleichen
            $zipFile = $this->stateDir . '/' . strtolower($this->productCode) . '-' . preg_replace('/[^0-9a-z.\-]/', '', $version) . '.zip';
            if (!$this->download($releaseId, $zipFile)) {
                return $this->fail($releaseId, 'Download fehlgeschlagen.', false);
            }
            if (filesize($zipFile) !== (int) $m['size'] || !hash_equals((string) $m['sha256'], (string) hash_file('sha256', $zipFile))) {
                @unlink($zipFile);
                return $this->fail($releaseId, 'Prüfsumme des Downloads stimmt nicht – Update nicht eingespielt.');
            }
            // 3. Einspielen mit Sicherung
            $res = $this->apply($zipFile, $version);
            @unlink($zipFile);
            if (!$res['ok']) {
                return $this->fail($releaseId, $res['message']);
            }
            @unlink($this->stateDir . '/state.json');
            if (function_exists('opcache_reset')) {
                @opcache_reset();
            }
            $this->postJson('/api/v1/updates/report', ['token' => (string) $this->token(), 'release_id' => $releaseId, 'status' => 'installed', 'version' => $version]);
            return ['ok' => true, 'installed' => true, 'version' => $version, 'backup' => $res['backup'], 'message' => "Update auf $version eingespielt."];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function inMaintenance(string $stateDir): bool
    {
        $f = rtrim($stateDir, '/') . '/wartung';
        // Hängt das Flag länger als 15 Minuten, ist etwas schiefgegangen – Seite nicht dauerhaft sperren
        return is_file($f) && filemtime($f) > time() - 900;
    }

    /** @return array{ok: bool, message: string, backup: string} */
    private function apply(string $zipFile, string $version): array
    {
        $zip = new ZipArchive();
        if ($zip->open($zipFile) !== true) {
            return ['ok' => false, 'message' => 'ZIP lässt sich nicht öffnen.', 'backup' => ''];
        }
        // Gemeinsamen obersten Ordner (z. B. "safetyhub/") abschneiden
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[$i] = (string) $zip->getNameIndex($i);
        }
        $prefix = '';
        $first = explode('/', reset($names) ?: '')[0] . '/';
        if ($first !== '/' && count(array_filter($names, static fn ($n) => !str_starts_with($n, $first))) === 0) {
            $prefix = $first;
        }
        $files = [];
        foreach ($names as $i => $name) {
            if (str_ends_with($name, '/')) {
                continue;
            }
            $rel = substr($name, strlen($prefix));
            if ($rel === '' || str_contains($rel, '..') || str_starts_with($rel, '/') || str_contains($rel, '\\') || str_contains($rel, "\0")) {
                $zip->close();
                return ['ok' => false, 'message' => 'Unzulässiger Pfad im Update: ' . $name, 'backup' => ''];
            }
            if ($this->kept($rel)) {
                continue;
            }
            $files[$i] = $rel;
        }
        if ($files === []) {
            $zip->close();
            return ['ok' => false, 'message' => 'Das Update enthält keine Programmdateien.', 'backup' => ''];
        }

        // Sicherung der Dateien, die ersetzt werden
        $backup = $this->stateDir . '/backup-' . preg_replace('/[^0-9a-z.\-]/', '', $this->currentVersion) . '-' . date('Ymd-His') . '.zip';
        $bz = new ZipArchive();
        if ($bz->open($backup, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            $zip->close();
            return ['ok' => false, 'message' => 'Sicherung kann nicht angelegt werden.', 'backup' => ''];
        }
        $created = [];
        foreach ($files as $rel) {
            $target = $this->appRoot . '/' . $rel;
            if (is_file($target)) {
                $bz->addFile($target, $rel);
            } else {
                $created[] = $rel;
            }
        }
        $bz->addFromString('.weitblick-update.json', (string) json_encode(['from' => $this->currentVersion, 'to' => $version, 'created' => $created, 'at' => date('c')]));
        if (!$bz->close()) {
            $zip->close();
            return ['ok' => false, 'message' => 'Sicherung konnte nicht geschrieben werden (Speicherplatz?).', 'backup' => ''];
        }

        // Einspielen
        $flag = $this->stateDir . '/wartung';
        @file_put_contents($flag, $version);
        $written = [];
        $error = '';
        foreach ($files as $i => $rel) {
            $target = $this->appRoot . '/' . $rel;
            $dir = dirname($target);
            $data = $zip->getFromIndex($i);
            if ($data === false || (!is_dir($dir) && !@mkdir($dir, 0755, true))) {
                $error = 'Datei kann nicht geschrieben werden: ' . $rel;
                break;
            }
            $tmp = $target . '.wbupd';
            if (@file_put_contents($tmp, $data) !== strlen($data) || !@rename($tmp, $target)) {
                @unlink($tmp);
                $error = 'Datei kann nicht geschrieben werden: ' . $rel . ' (Schreibrechte prüfen)';
                break;
            }
            $written[] = $rel;
        }
        $zip->close();
        if ($error !== '') {
            $this->restore($backup, $written, $created);
            @unlink($flag);
            return ['ok' => false, 'message' => $error . ' – alter Stand wiederhergestellt.', 'backup' => $backup];
        }
        @unlink($flag);
        $this->pruneBackups();
        return ['ok' => true, 'message' => '', 'backup' => $backup];
    }

    /** @param list<string> $written @param list<string> $created */
    private function restore(string $backup, array $written, array $created): void
    {
        $bz = new ZipArchive();
        if ($bz->open($backup) === true) {
            foreach ($written as $rel) {
                if (in_array($rel, $created, true)) {
                    @unlink($this->appRoot . '/' . $rel);
                    continue;
                }
                $data = $bz->getFromName($rel);
                if ($data !== false) {
                    @file_put_contents($this->appRoot . '/' . $rel, $data);
                }
            }
            $bz->close();
        }
    }

    private function pruneBackups(int $keep = 3): void
    {
        $files = glob($this->stateDir . '/backup-*.zip') ?: [];
        usort($files, static fn ($a, $b) => filemtime($b) <=> filemtime($a));
        foreach (array_slice($files, $keep) as $f) {
            @unlink($f);
        }
    }

    private function kept(string $rel): bool
    {
        foreach ($this->keep as $k) {
            $k = ltrim($k, '/');
            if ($rel === rtrim($k, '/') || (str_ends_with($k, '/') && str_starts_with($rel, $k))) {
                return true;
            }
        }
        return false;
    }

    private function fail(int $releaseId, string $message, bool $report = true): array
    {
        if ($report && ($token = $this->token()) !== null) {
            $this->postJson('/api/v1/updates/report', ['token' => $token, 'release_id' => $releaseId, 'status' => 'failed', 'message' => $message, 'version' => $this->currentVersion]);
        }
        return ['ok' => false, 'installed' => false, 'message' => $message];
    }

    private function token(): ?string
    {
        $t = is_file($this->licenseCacheFile) ? trim((string) file_get_contents($this->licenseCacheFile)) : '';
        return $t !== '' && $this->verify($t) !== null ? $t : null;
    }

    /** @return array<string, mixed>|null */
    private function verify(string $token): ?array
    {
        $parts = explode('.', trim($token));
        $pk = base64_decode($this->publicKeyB64, true);
        if (count($parts) !== 2 || $pk === false || strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return null;
        }
        $dec = static fn (string $s): string => (string) base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4));
        $sig = $dec($parts[1]);
        if (strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES || !sodium_crypto_sign_verify_detached($sig, $parts[0], $pk)) {
            return null;
        }
        $data = json_decode($dec($parts[0]), true);
        return is_array($data) && ($data['product'] ?? null) === $this->productCode ? $data : null;
    }

    private function download(int $releaseId, string $target): bool
    {
        $fh = fopen($target, 'wb');
        if ($fh === false) {
            return false;
        }
        $ch = curl_init(rtrim($this->baseUrl, '/') . '/api/v1/updates/download');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['token' => (string) $this->token(), 'release_id' => $releaseId]),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_FILE => $fh,
            CURLOPT_TIMEOUT => max(60, $this->timeoutSeconds * 10),
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $ok = curl_exec($ch) !== false && (int) curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
        curl_close($ch);
        fclose($fh);
        if (!$ok) {
            @unlink($target);
        }
        return $ok;
    }

    /** @return array{0: int, 1: array<string, mixed>|null} */
    private function postJson(string $path, array $body): array
    {
        $ch = curl_init(rtrim($this->baseUrl, '/') . $path);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return [$status, is_array($data) ? $data : null];
    }

    private function state(): ?array
    {
        $f = $this->stateDir . '/state.json';
        $s = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
        return is_array($s) ? $s : null;
    }

    private function writeState(array $s): void
    {
        if (!is_dir($this->stateDir)) {
            @mkdir($this->stateDir, 0750, true);
        }
        @file_put_contents($this->stateDir . '/state.json', json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
}

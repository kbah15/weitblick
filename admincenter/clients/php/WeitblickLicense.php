<?php
declare(strict_types=1);

/**
 * WEITBLICK Lizenz-Client für PHP-Produkte (SafetyHub, ELINA, LOGIG-PRO …).
 * Eine Datei, keine Abhängigkeiten außer ext-sodium und ext-curl (beide bei World4You vorhanden).
 *
 *   $lic = new WeitblickLicense(
 *       'https://weitblick.at/admincenter/public/index.php?r=', // Adresse des Admincenters (mit pretty_urls: 'https://admin.weitblick.at')
 *       'SAFETYHUB',                            // Produktcode
 *       'x8/uydLTnGMP4T1nk…',                   // öffentlicher Schlüssel (System & Update)
 *       __DIR__ . '/storage/license.json'       // hier wird die Bescheinigung zwischengespeichert
 *   );
 *   $state = $lic->check($email, $key);         // beim Login und z. B. 1x täglich
 *   if (!$state['valid']) { … Hinweis anzeigen, geschützte Aktionen sperren … }
 *
 * Ablauf: Ist die gespeicherte Bescheinigung noch gültig, wird das Admincenter nicht gefragt.
 * Sonst wird online geprüft. Ist das Admincenter nicht erreichbar, gilt die letzte Bescheinigung
 * noch grace_days Tage weiter (Kulanz). Eine Ablehnung (gesperrt, widerrufen …) gilt sofort.
 */
final class WeitblickLicense
{
    public function __construct(
        private string $baseUrl,
        private string $productCode,
        private string $publicKeyB64,
        private string $cacheFile,
        private int $timeoutSeconds = 8,
        private string $version = ''   // ab Admincenter 1.8.0: installierte Version mitschicken (z. B. APP_VERSION)
    ) {
    }

    /** @return array{valid: bool, reason: string, message: string, offline?: bool, license?: array<string, mixed>} */
    public function check(string $email, string $licenseKey, bool $forceOnline = false): array
    {
        $cached = $this->readCache();
        if (!$forceOnline && $cached !== null && $cached['exp'] > time()
            && hash_equals((string) $cached['email'], mb_strtolower(trim($email)))) {
            return ['valid' => true, 'reason' => 'ok', 'message' => 'Lizenz gültig', 'license' => $cached];
        }

        $response = $this->post('/api/v1/license/validate', [
            'product' => $this->productCode,
            'email' => $email,
            'license_key' => $licenseKey,
            'installation_id' => $this->installationId(),
            'label' => (string) ($_SERVER['SERVER_NAME'] ?? gethostname()),
            'version' => $this->version,
        ]);

        if ($response === null) {
            // Admincenter nicht erreichbar: Kulanzfrist
            if ($cached !== null && $cached['exp'] + (int) $cached['grace_days'] * 86400 > time()) {
                return ['valid' => true, 'reason' => 'ok', 'message' => 'Lizenz gültig (offline, Kulanzfrist)', 'offline' => true, 'license' => $cached];
            }
            return ['valid' => false, 'reason' => 'unreachable', 'message' => 'Lizenzserver nicht erreichbar'];
        }
        if (!empty($response['valid']) && is_string($response['token'] ?? null)) {
            $payload = $this->verify($response['token']);
            if ($payload === null
                || $payload['product'] !== $this->productCode
                || $payload['installation_id'] !== $this->installationId()) {
                return ['valid' => false, 'reason' => 'bad_signature', 'message' => 'Antwort des Lizenzservers ungültig'];
            }
            @file_put_contents($this->cacheFile, $response['token'], LOCK_EX);
            return ['valid' => true, 'reason' => 'ok', 'message' => 'Lizenz gültig', 'license' => $payload];
        }
        @unlink($this->cacheFile);
        return [
            'valid' => false,
            'reason' => (string) ($response['reason'] ?? 'invalid'),
            'message' => (string) ($response['message'] ?? 'Lizenz ungültig'),
        ];
    }

    /** Stabile ID dieser Installation (wird beim ersten Aufruf erzeugt). */
    public function installationId(): string
    {
        $file = dirname($this->cacheFile) . '/installation-id';
        $id = is_file($file) ? trim((string) file_get_contents($file)) : '';
        if ($id === '') {
            $id = bin2hex(random_bytes(16));
            @file_put_contents($file, $id, LOCK_EX);
        }
        return $id;
    }

    /** @return array<string, mixed>|null */
    private function readCache(): ?array
    {
        if (!is_file($this->cacheFile)) {
            return null;
        }
        $p = $this->verify((string) file_get_contents($this->cacheFile));
        if ($p === null || $p['product'] !== $this->productCode || $p['installation_id'] !== $this->installationId()) {
            return null;
        }
        return $p;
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
        return is_array($data) && isset($data['exp'], $data['product'], $data['email'], $data['installation_id']) ? $data : null;
    }

    /** @param array<string, string> $body @return array<string, mixed>|null null = nicht erreichbar */
    private function post(string $path, array $body): ?array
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
        if (!is_string($raw) || $status === 0 || $status >= 500 || $status === 429) {
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }
}

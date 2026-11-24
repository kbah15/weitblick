<?php
declare(strict_types=1);

namespace Admincenter\Licensing;

use Admincenter\Core\Config;

/**
 * Signiert Lizenzbescheinigungen mit Ed25519 (libsodium).
 * Der geheime Schlüssel steht nur in config.php (license.signing_secret, Base64),
 * die Produkte bekommen nur den öffentlichen Schlüssel.
 */
final class Signer
{
    public static function generateKeypair(): array
    {
        $kp = sodium_crypto_sign_keypair();
        return [
            'secret' => base64_encode(sodium_crypto_sign_secretkey($kp)),
            'public' => base64_encode(sodium_crypto_sign_publickey($kp)),
        ];
    }

    private static function secret(): string
    {
        $b64 = (string) Config::get('license.signing_secret', '');
        $raw = base64_decode($b64, true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new \RuntimeException('license.signing_secret fehlt oder ist ungültig (config.php).');
        }
        return $raw;
    }

    public static function publicKey(): string
    {
        return base64_encode(sodium_crypto_sign_publickey_from_secretkey(self::secret()));
    }

    /** @param array<string, mixed> $payload */
    public static function sign(array $payload): string
    {
        $body = self::b64url((string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $sig = sodium_crypto_sign_detached($body, self::secret());
        return $body . '.' . self::b64url($sig);
    }

    /**
     * Prüfung, wie sie auch ein Produkt mit dem öffentlichen Schlüssel macht.
     * @return array<string, mixed>|null
     */
    public static function verify(string $token, string $publicKeyB64): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            return null;
        }
        $pk = base64_decode($publicKeyB64, true);
        $sig = self::b64urlDecode($parts[1]);
        if ($pk === false || strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return null;
        }
        if (!sodium_crypto_sign_verify_detached($sig, $parts[0], $pk)) {
            return null;
        }
        $data = json_decode(self::b64urlDecode($parts[0]), true);
        return is_array($data) ? $data : null;
    }

    public static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function b64urlDecode(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4));
    }
}

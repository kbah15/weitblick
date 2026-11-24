<?php
declare(strict_types=1);

namespace Admincenter\Core;

/**
 * Verschlüsselt Zugangsdaten, die im Admincenter gepflegt werden (z. B. Postfach-Passwort),
 * bevor sie in der Datenbank landen. Der Schlüssel wird aus license.key_pepper abgeleitet,
 * steht also nur in config.php und nie in der Datenbank.
 */
final class Secret
{
    public static function encrypt(string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::key()));
    }

    public static function decrypt(string $stored): string
    {
        if ($stored === '' || !str_starts_with($stored, 'v1:')) {
            return '';
        }
        $raw = base64_decode(substr($stored, 3), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return '';
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            self::key()
        );
        return $plain === false ? '' : $plain;
    }

    private static function key(): string
    {
        $pepper = (string) Config::get('license.key_pepper', '');
        if ($pepper === '') {
            throw new \RuntimeException('license.key_pepper fehlt in config.php');
        }
        return hash_hmac('sha256', 'admincenter-secret-v1', $pepper, true);
    }
}

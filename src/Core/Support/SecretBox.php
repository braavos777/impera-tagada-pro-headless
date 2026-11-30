<?php

/**
 * @author Artem <gammaironak@gmail.com>
 */
declare(strict_types=1);

namespace ImperaTagadaProHeadless\Core\Support;

use RuntimeException;

/**
 * At-rest encryption of the shop key secrets kept in the domain pool table:
 * AES-256-GCM under a key derived from this site's wp-config salts, so a dump
 * of the database alone does not hand out the secrets.
 *
 * Stored format: "v1:" base64(iv[12] . tag[16] . ciphertext).
 */
final class SecretBox
{
    private const PREFIX = 'v1:';

    private const INFO = 'impera-tagada-pro-headless/shop-key-secret-v1';

    public static function encrypt(string $plain): string
    {
        $iv  = random_bytes(12);
        $tag = '';

        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);

        if ($cipher === false) {
            throw new RuntimeException('Unable to encrypt the shop key secret.');
        }

        return self::PREFIX . base64_encode($iv . $tag . $cipher);
    }

    /**
     * '' when the value is empty, damaged, or was encrypted under other salts.
     */
    public static function decrypt(?string $stored): string
    {
        if ($stored === null || !str_starts_with($stored, self::PREFIX)) {
            return '';
        }

        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);

        if ($raw === false || strlen($raw) <= 28) {
            return '';
        }

        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));

        return $plain === false ? '' : $plain;
    }

    private static function key(): string
    {
        return hash_hkdf('sha256', wp_salt('auth') . wp_salt('secure_auth'), 32, self::INFO);
    }
}

<?php
// Копия admin-p/packages/shop-connect (scripts/sync_shop_connect.py) — не править здесь.

declare(strict_types=1);

namespace ImperaTagadaProHeadless\Core\ShopConnect;

use RuntimeException;

/**
 * Шифрование секрета ключа магазина в строке домена: AES-256-GCM под ключом из
 * солей wp-config, чтобы одного дампа базы не хватало для подписи от имени магазина.
 *
 * Формат хранения: "v1:" base64(iv[12] . tag[16] . шифротекст).
 * $info у каждого плагина свой (например 'impera-gateway-stripe/shop-key-secret-v1'):
 * секрет одного плагина не расшифровывается ключом другого.
 */
final class SecretBox
{
    private const PREFIX = 'v1:';

    public static function encrypt(string $plain, string $info): string
    {
        $iv  = random_bytes(12);
        $tag = '';

        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::key($info), OPENSSL_RAW_DATA, $iv, $tag);

        if ($cipher === false) {
            throw new RuntimeException('Unable to encrypt the shop key secret.');
        }

        return self::PREFIX . base64_encode($iv . $tag . $cipher);
    }

    /**
     * '' — пусто, повреждено или зашифровано под другими солями.
     */
    public static function decrypt(?string $stored, string $info): string
    {
        if ($stored === null || !str_starts_with($stored, self::PREFIX)) {
            return '';
        }

        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);

        if ($raw === false || strlen($raw) <= 28) {
            return '';
        }

        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key($info), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));

        return $plain === false ? '' : $plain;
    }

    private static function key(string $info): string
    {
        return hash_hkdf('sha256', wp_salt('auth') . wp_salt('secure_auth'), 32, $info);
    }
}

<?php
// Копия admin-p/packages/shop-connect (scripts/sync_shop_connect.py) — не править здесь.

declare(strict_types=1);

namespace ImperaTagadaProHeadless\Core\ShopConnect;

use InvalidArgumentException;

/**
 * Строка подключения магазина к одному прокси (контракт v1, раздел 3.2):
 *
 *     impera1.<base64url(JSON)>
 *     JSON = {"v":1,"proxy":"https://proxy.example","gateway":"stripe",
 *             "key_id":"mk_0123456789abcdef","secret":"<≥32>","modes":["test","live"]}
 *
 * Плагин мерчанта добавляет домен прокси и его ключ только из такой строки.
 * Ошибка разбора — InvalidArgumentException с кодом причины в сообщении
 * (bad_format, bad_version, bad_proxy, wrong_gateway, bad_key_id, bad_secret, bad_modes).
 */
final class ConnectionString
{
    public const PREFIX = 'impera1.';

    public const KEY_ID_PATTERN = '/^mk_[a-f0-9]{16}$/';

    public const MIN_SECRET_LENGTH = 32;

    public const MAX_SECRET_LENGTH = 256;

    public const MODES = ['test', 'live'];

    /**
     * @param list<string> $modes
     */
    private function __construct(
        public readonly string $proxy,
        public readonly string $host,
        public readonly string $gateway,
        public readonly string $keyId,
        public readonly string $secret,
        public readonly array $modes,
    ) {
    }

    /**
     * @param string|list<string> $gateways код шлюза этого плагина (или несколько допустимых)
     */
    public static function parse(string $raw, string|array $gateways): self
    {
        $raw = preg_replace('/\s+/', '', $raw) ?? '';

        if (!str_starts_with($raw, self::PREFIX)) {
            throw new InvalidArgumentException('bad_format');
        }

        $json = self::base64UrlDecode(substr($raw, strlen(self::PREFIX)));
        $data = $json === null ? null : json_decode($json, true);

        if (!is_array($data)) {
            throw new InvalidArgumentException('bad_format');
        }

        if (($data['v'] ?? null) !== 1) {
            throw new InvalidArgumentException('bad_version');
        }

        $proxy = is_string($data['proxy'] ?? null) ? rtrim(trim($data['proxy']), '/') : '';
        $parts = $proxy === '' ? false : parse_url($proxy);

        if (
            !is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || !isset($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || preg_match('/^[a-z0-9.-]+$/i', (string) $parts['host']) !== 1
        ) {
            throw new InvalidArgumentException('bad_proxy');
        }

        $gateway = is_string($data['gateway'] ?? null) ? $data['gateway'] : '';

        if (!in_array($gateway, (array) $gateways, true)) {
            throw new InvalidArgumentException('wrong_gateway');
        }

        $keyId = is_string($data['key_id'] ?? null) ? $data['key_id'] : '';

        if (preg_match(self::KEY_ID_PATTERN, $keyId) !== 1) {
            throw new InvalidArgumentException('bad_key_id');
        }

        $secret = is_string($data['secret'] ?? null) ? $data['secret'] : '';
        $length = strlen($secret);

        if ($length < self::MIN_SECRET_LENGTH || $length > self::MAX_SECRET_LENGTH || preg_match('/\s/', $secret) === 1) {
            throw new InvalidArgumentException('bad_secret');
        }

        $modes = $data['modes'] ?? self::MODES;

        if (!is_array($modes) || $modes === [] || array_diff($modes, self::MODES) !== []) {
            throw new InvalidArgumentException('bad_modes');
        }

        $host = strtolower((string) $parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');

        return new self($proxy, $host, $gateway, $keyId, $secret, array_values(array_unique($modes)));
    }

    /**
     * Сборка строки: выдача ключа на прокси и в кабинете, тесты.
     *
     * @param list<string> $modes
     */
    public static function build(string $proxy, string $gateway, string $keyId, string $secret, array $modes = self::MODES): string
    {
        $json = json_encode([
            'v'       => 1,
            'proxy'   => rtrim($proxy, '/'),
            'gateway' => $gateway,
            'key_id'  => $keyId,
            'secret'  => $secret,
            'modes'   => array_values($modes),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return self::PREFIX . rtrim(strtr(base64_encode((string) $json), '+/', '-_'), '=');
    }

    /**
     * Понятное сообщение для экрана настроек по коду ошибки parse().
     */
    public static function message(string $code): string
    {
        return match ($code) {
            'bad_format'    => 'This is not a connection string: it must start with "impera1." and be copied whole.',
            'bad_version'   => 'This connection string is of a newer version: update the plugin.',
            'bad_proxy'     => 'The proxy address in the connection string must be an https:// address.',
            'wrong_gateway' => 'This connection string was issued for another payment gateway.',
            'bad_key_id'    => 'The key id in the connection string is damaged.',
            'bad_secret'    => 'The key secret in the connection string is damaged.',
            'bad_modes'     => 'The modes in the connection string are damaged.',
            default         => 'The connection string is not valid.',
        };
    }

    private static function base64UrlDecode(string $value): ?string
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9_-]+={0,2}$/', $value) !== 1) {
            return null;
        }

        $decoded = base64_decode(strtr(rtrim($value, '='), '-_', '+/') . str_repeat('=', (4 - strlen(rtrim($value, '=')) % 4) % 4), true);

        return $decoded === false ? null : $decoded;
    }
}

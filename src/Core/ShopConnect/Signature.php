<?php
// Копия admin-p/packages/shop-connect (scripts/sync_shop_connect.py) — не править здесь.

declare(strict_types=1);

namespace ImperaTagadaProHeadless\Core\ShopConnect;

/**
 * Подпись ShopKey v1 — байт в байт как SignedRequest на прокси:
 * заголовки X-Key-Id, X-Timestamp, X-Request-Id, X-Signature, где подпись —
 * HMAC-SHA256 секретом от
 *     "v1\n" METHOD "\n" rest_route "\n" timestamp "\n" request_id "\n" sha256_hex(body)
 * Тело кодируется один раз, подписываются и отправляются те же байты.
 * Ответ прокси несёт X-Signature = HMAC-SHA256(сырое тело, секрет).
 *
 * X-Impera-Plugin: <код>/<версия> — справочный заголовок (контракт v1, 2.4),
 * в подпись не входит.
 */
final class Signature
{
    public const VERSION = 'v1';

    public const MAX_SKEW = 300;

    public const PLUGIN_HEADER = 'X-Impera-Plugin';

    /**
     * @return array<string, string>
     */
    public static function headers(string $keyId, string $secret, string $method, string $route, string $body, string $plugin = ''): array
    {
        $timestamp = (string) time();
        $requestId = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : bin2hex(random_bytes(16));

        $headers = [
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
            'X-Key-Id'     => $keyId,
            'X-Timestamp'  => $timestamp,
            'X-Request-Id' => $requestId,
            'X-Signature'  => self::sign($secret, $method, $route, $timestamp, $requestId, $body),
        ];

        if ($plugin !== '') {
            $headers[self::PLUGIN_HEADER] = $plugin;
        }

        return $headers;
    }

    public static function sign(string $secret, string $method, string $route, string $timestamp, string $requestId, string $body): string
    {
        $payload = implode("\n", [
            self::VERSION,
            strtoupper($method),
            $route,
            $timestamp,
            $requestId,
            hash('sha256', $body),
        ]);

        return hash_hmac('sha256', $payload, $secret);
    }

    public static function isValidAnswer(string $secret, string $body, string $signature): bool
    {
        return $secret !== ''
            && $signature !== ''
            && hash_equals(hash_hmac('sha256', $body, $secret), $signature);
    }

    /**
     * Проверка входящего запроса прокси без учёта повтора (повтор — checkReplay()).
     * $secretFor(keyId) возвращает секрет домена с этим ключом или '' — домен
     * ищется по key_id в любом статусе: заблокированный после оплаты домен
     * продолжает сообщать о ней.
     *
     * @param array<string, string> $headers  X-Key-Id, X-Timestamp, X-Request-Id, X-Signature
     * @param callable(string): string $secretFor
     * @return string|null key_id, которым подписан запрос
     */
    public static function verifyPush(array $headers, string $method, string $route, string $body, callable $secretFor, ?int $now = null): ?string
    {
        $keyId     = trim((string) ($headers['X-Key-Id'] ?? ''));
        $timestamp = trim((string) ($headers['X-Timestamp'] ?? ''));
        $requestId = trim((string) ($headers['X-Request-Id'] ?? ''));
        $signature = trim((string) ($headers['X-Signature'] ?? ''));
        $now     ??= time();

        if (
            preg_match(ConnectionString::KEY_ID_PATTERN, $keyId) !== 1
            || preg_match('/^\d{9,11}$/', $timestamp) !== 1
            || abs($now - (int) $timestamp) > self::MAX_SKEW
            || preg_match('/^[A-Za-z0-9-]{16,64}$/', $requestId) !== 1
            || $signature === ''
        ) {
            return null;
        }

        $secret = (string) $secretFor($keyId);

        if (strlen($secret) < ConnectionString::MIN_SECRET_LENGTH) {
            return null;
        }

        return hash_equals(self::sign($secret, $method, $route, $timestamp, $requestId, $body), $signature) ? $keyId : null;
    }

    /**
     * Запоминает request id на окно допуска времени. false — такой запрос уже был.
     */
    public static function checkReplay(string $prefix, string $keyId, string $requestId): bool
    {
        $key = $prefix . md5($keyId . '|' . $requestId);

        if (get_transient($key) !== false) {
            return false;
        }

        set_transient($key, 1, 2 * self::MAX_SKEW + 60);

        return true;
    }

    /**
     * REST-маршрут из "https://proxy/?rest_route=/ns/v1/path" или "/wp-json/ns/v1/path".
     */
    public static function routeOf(string $url): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);

        if (is_string($params['rest_route'] ?? null)) {
            return $params['rest_route'];
        }

        $path = (string) parse_url($url, PHP_URL_PATH);
        $pos  = strpos($path, '/wp-json/');

        return $pos === false ? $path : substr($path, $pos + strlen('/wp-json'));
    }

    /**
     * Хост домена прокси из адреса запроса — по нему ищется строка домена и её ключ.
     */
    public static function hostOf(string $url): string
    {
        $parts = parse_url(str_contains($url, '://') ? $url : 'https://' . $url);
        $host  = strtolower((string) ($parts['host'] ?? ''));

        return $host === '' ? '' : $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
}

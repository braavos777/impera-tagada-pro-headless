<?php

/**
 * @author Artem <gammaironak@gmail.com>
 */
declare(strict_types=1);

namespace ImperaTagadaProHeadless\Core\Support;

use ImperaTagadaProHeadless\Core\ImperaMain;
use ImperaTagadaProHeadless\Modules\ProxyManager\Domain\Domain;
use ImperaTagadaProHeadless\Modules\ProxyManager\Domain\WpDbDomainRepository;
use WeakMap;
use WP_REST_Request;

/**
 * This shop's keys for the Tagada proxies. Every proxy domain in the pool is
 * its own proxy install with its own shop key registry, so every domain
 * carries the key id and secret issued on THAT proxy ("Shop keys") for this
 * shop - a key of one proxy is worthless on another.
 *
 * Signature protocol v1 - must match SignedRequest on the proxy byte for byte:
 * headers X-Key-Id, X-Timestamp, X-Request-Id, X-Signature, where the signature
 * is HMAC-SHA256 under the secret of
 *     "v1\n" METHOD "\n" rest_route "\n" timestamp "\n" request_id "\n" sha256_hex(body)
 * The body is encoded once and exactly those bytes are signed and sent. The
 * proxy's answers carry X-Signature = HMAC-SHA256(raw body, secret).
 */
final class ShopKey
{
    public const VERSION = 'v1';

    public const MAX_SKEW = 300;

    /** @var WeakMap<WP_REST_Request, Domain>|null */
    private static ?WeakMap $verified = null;

    /**
     * Whether the pool can serve a payment at all: an active domain with a key.
     */
    public static function isConfigured(): bool
    {
        return self::repository()->hasUsableDomain();
    }

    /**
     * @return array<string, string>
     */
    public static function headers(Domain $domain, string $method, string $route, string $body): array
    {
        $timestamp = (string) time();
        $requestId = wp_generate_uuid4();

        return [
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
            'X-Key-Id'     => (string) $domain->getKeyId(),
            'X-Timestamp'  => $timestamp,
            'X-Request-Id' => $requestId,
            'X-Signature'  => self::sign($domain->secret(), $method, $route, $timestamp, $requestId, $body),
        ];
    }

    /**
     * An answer of the proxy: X-Signature over the exact body, that domain's secret.
     */
    public static function isValidAnswer(Domain $domain, string $body, string $signature): bool
    {
        return $domain->hasKey()
            && $signature !== ''
            && hash_equals(hash_hmac('sha256', $body, $domain->secret()), $signature);
    }

    /**
     * A push from a proxy: the key id of a domain in the pool, a fresh
     * timestamp, the signature over the raw body under that domain's secret,
     * and a request id not seen before. Returns the domain whose key signed it.
     *
     * Any domain status: a domain blocked after it took a payment still
     * reports on that payment.
     */
    public static function verify(WP_REST_Request $request): ?Domain
    {
        $keyId     = trim((string) $request->get_header('X-Key-Id'));
        $timestamp = trim((string) $request->get_header('X-Timestamp'));
        $requestId = trim((string) $request->get_header('X-Request-Id'));
        $signature = trim((string) $request->get_header('X-Signature'));

        if (
            preg_match('/^\d{9,11}$/', $timestamp) !== 1
            || abs(time() - (int) $timestamp) > self::MAX_SKEW
            || preg_match('/^[A-Za-z0-9-]{16,64}$/', $requestId) !== 1
            || $signature === ''
        ) {
            return null;
        }

        $domain = self::repository()->findByKeyId($keyId);

        if ($domain === null || !$domain->hasKey() || !hash_equals((string) $domain->getKeyId(), $keyId)) {
            return null;
        }

        $expected = self::sign($domain->secret(), $request->get_method(), $request->get_route(), $timestamp, $requestId, (string) $request->get_body());

        if (!hash_equals($expected, $signature)) {
            return null;
        }

        $replayKey = ltrim(ImperaMain::config()->keyPrefix, '_') . '_rid_' . md5($keyId . '|' . $requestId);

        if (get_transient($replayKey) !== false) {
            return null;
        }

        set_transient($replayKey, 1, 2 * self::MAX_SKEW + 60);

        self::$verified ??= new WeakMap();
        self::$verified[$request] = $domain;

        return $domain;
    }

    /**
     * The domain whose key verify() accepted for this very request.
     */
    public static function verifiedDomain(WP_REST_Request $request): ?Domain
    {
        return self::$verified[$request] ?? null;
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

    private static function repository(): WpDbDomainRepository
    {
        return ImperaMain::resolve(WpDbDomainRepository::class);
    }
}

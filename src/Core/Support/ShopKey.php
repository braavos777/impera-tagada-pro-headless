<?php

/**
 * @author Artem <gammaironak@gmail.com>
 */
declare(strict_types=1);

namespace ImperaTagadaProHeadless\Core\Support;

use ImperaTagadaProHeadless\Core\ImperaMain;
use ImperaTagadaProHeadless\Core\ShopConnect\Signature;
use ImperaTagadaProHeadless\Modules\ProxyManager\Domain\Domain;
use ImperaTagadaProHeadless\Modules\ProxyManager\Domain\WpDbDomainRepository;
use WeakMap;
use WP_REST_Request;

/**
 * This shop's keys for the Tagada proxies. Every proxy domain in the pool is
 * its own proxy install with its own shop key registry, so every domain
 * carries the key id and secret issued on THAT proxy - a key of one proxy is
 * worthless on another. A domain gets into the pool only from a connection
 * string issued for it (contract v1, 3.2).
 *
 * Signature protocol v1 lives in Core\ShopConnect\Signature (a copy of
 * admin-p/packages/shop-connect), byte for byte as SignedRequest on the proxy.
 */
final class ShopKey
{
    /** Gateway code of the proxy (contract v1, 1): a connection string for another gateway is refused. */
    public const GATEWAY = 'tagada';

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
        return Signature::headers((string) $domain->getKeyId(), $domain->secret(), $method, $route, $body, self::pluginTag());
    }

    /**
     * An answer of the proxy: X-Signature over the exact body, that domain's secret.
     */
    public static function isValidAnswer(Domain $domain, string $body, string $signature): bool
    {
        return $domain->hasKey() && Signature::isValidAnswer($domain->secret(), $body, $signature);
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
        $domain  = null;
        $headers = [];

        foreach (['X-Key-Id', 'X-Timestamp', 'X-Request-Id', 'X-Signature'] as $name) {
            $headers[$name] = (string) $request->get_header($name);
        }

        $keyId = Signature::verifyPush(
            $headers,
            $request->get_method(),
            $request->get_route(),
            (string) $request->get_body(),
            static function (string $keyId) use (&$domain): string {
                $domain = self::repository()->findByKeyId($keyId);

                return $domain !== null && $domain->hasKey() ? $domain->secret() : '';
            }
        );

        if ($keyId === null || $domain === null) {
            return null;
        }

        $prefix = ltrim(ImperaMain::config()->keyPrefix, '_') . '_rid_';

        if (!Signature::checkReplay($prefix, $keyId, trim($headers['X-Request-Id']))) {
            return null;
        }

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

    /**
     * X-Impera-Plugin: "<plugin code>/<version>", for reference only (contract v1, 2.4).
     */
    public static function pluginTag(): string
    {
        $config = ImperaMain::config();

        return $config->slug . '/' . $config->version;
    }

    private static function repository(): WpDbDomainRepository
    {
        return ImperaMain::resolve(WpDbDomainRepository::class);
    }
}

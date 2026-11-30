<?php

/**
 * @author Artem <gammaironak@gmail.com>
 */
declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\PaymentGateway\RestApi;

use ImperaTagadaProHeadless\Core\Config\MetaKey;
use ImperaTagadaProHeadless\Core\ImperaMain;
use ImperaTagadaProHeadless\Core\RestApi\Action;
use ImperaTagadaProHeadless\Core\RestApi\Contract\AbstractRoute;
use ImperaTagadaProHeadless\Core\Support\Utils;
use ImperaTagadaProHeadless\Modules\PaymentGateway\Exceptions\PaymentProcessException;
use ImperaTagadaProHeadless\Modules\PaymentGateway\Support\PaymentUtils;
use ImperaTagadaProHeadless\Modules\PaymentGateway\UseCases\PaymentReconciler;
use ImperaTagadaProHeadless\Modules\PaymentGateway\WcGatewaySettings;
use ImperaTagadaProHeadless\Modules\ProxyManager\Domain\Domain;
use ImperaTagadaProHeadless\Modules\ProxyManager\Domain\WpDbDomainRepository;
use ImperaTagadaProHeadless\Modules\ProxyManager\DomainRotationService;
use Throwable;
use WC_Order;
use WP_REST_Request;
use WP_REST_Response;

/**
 * POST /card/frame-link {order_id, order_key} - hands a headless storefront
 * the proxy's card form URL for an order it has just placed (Store API
 * /checkout without a token: the order waits as pending).
 *
 * This is where the proxy domain is chosen: the rotation's current domain,
 * stored on the order (MetaKey::ProxyDomain) together with the link
 * (MetaKey::FrameUrl). The card token the form makes belongs to that proxy,
 * so the capture later goes through it with the key the shop holds for it.
 * Asking again for the same order keeps its domain while that domain is
 * still active - reopening the payment window does not rotate.
 *
 * The session token is an HMAC of this shop's home domain (Utils::siteToken);
 * the domain itself is in neither the URL nor anything the proxy sends to the
 * browser.
 *
 * Public on purpose (a headless storefront has no WP user and no nonce), so
 * the order is addressed by its id AND its order key - a guessed id gets
 * nowhere - and every refusal looks the same to the caller.
 */
final class CardFrameRoute extends AbstractRoute
{
    public const BASE_URL = '/card/frame-link';

    private const ORDER_KEY_PATTERN = '/^wc_order_[A-Za-z0-9]{1,64}$/';

    public function defineActions(): array
    {
        return [
            Action::post(self::BASE_URL, [$this, 'frameLink']),
        ];
    }

    public function frameLink(WP_REST_Request $request): WP_REST_Response
    {
        $logger   = ImperaMain::logger();
        $config   = ImperaMain::config();
        $settings = ImperaMain::resolve(WcGatewaySettings::class);

        // A public route must not hand out links for a gateway that is switched off.
        if ($settings->get('enabled') !== 'yes') {
            $logger->warn('Card frame link requested but the gateway is disabled.');
            return self::unavailable('impera_tagada_disabled');
        }
        if (!$settings->isPaymentMethodAdvanced()) {
            $logger->error('Card frame link requested but the checkout flow is not the card form.');
            return self::unavailable('impera_tagada_not_advanced');
        }

        $orderId  = Utils::parseInteger($request->get_param('order_id'), 0) ?? 0;
        $orderKey = $request->get_param('order_key');
        $orderKey = is_string($orderKey) ? trim($orderKey) : '';
        $order    = $orderId > 0 ? wc_get_order($orderId) : null;

        if (
            !$order instanceof WC_Order
            || preg_match(self::ORDER_KEY_PATTERN, $orderKey) !== 1
            || !hash_equals((string) $order->get_order_key(), $orderKey)
        ) {
            $logger->warn(sprintf('Card frame link refused: unknown order or wrong order key | wc=%d', $orderId));
            return self::notFound();
        }

        if (
            $order->get_payment_method() !== $config->gatewayId
            || $order->is_paid()
            || !$order->needs_payment()
            || !$order->has_status(['pending', 'failed'])
        ) {
            $logger->warn(sprintf(
                'Card frame link refused: the order is not awaiting a card payment (status %s, method %s) | wc=%d',
                $order->get_status(),
                $order->get_payment_method(),
                $orderId
            ));
            return self::notFound();
        }

        // A payment whose outcome is not known is settled before a new one.
        if (ImperaMain::resolve(PaymentReconciler::class)->isUnknown($order)) {
            return new WP_REST_Response([
                'code'    => 'impera_tagada_payment_unknown',
                'message' => 'Your previous payment for this order is still being verified. Please wait a few minutes before trying again.',
            ], 409);
        }

        try {
            return PaymentUtils::withOrderLock($order, function () use ($order, $settings, $config, $logger): WP_REST_Response {
                $order    = wc_get_order($order->get_id()) ?: $order;
                $previous = (string) $order->get_meta($config->meta(MetaKey::ProxyDomain));
                $domain   = $this->domainFor($previous);

                if ($domain === null) {
                    $logger->error(sprintf('Card frame link: no active proxy domain with a shop key | wc=%d', $order->get_id()));
                    return self::unavailable('impera_tagada_no_proxy_domain');
                }

                $url = Utils::buildFullProxyUrl($domain, $settings->getMode());

                $order->update_meta_data($config->meta(MetaKey::ProxyDomain), (string) $domain->getDomain());
                $order->update_meta_data($config->meta(MetaKey::FrameUrl), $url);
                $order->save_meta_data();

                if ($previous !== $domain->getDomain()) {
                    $order->add_order_note(sprintf('Card form issued on Tagada proxy %s.', $domain->getDomain()));
                }

                $logger->info(sprintf('Card frame link issued | wc=%d proxy=%s', $order->get_id(), $domain->getDomain()));

                return new WP_REST_Response([
                    'url'    => $url,
                    'origin' => Utils::buildDomain((string) $domain->getDomain()),
                ], 200);
            });
        } catch (PaymentProcessException $e) {
            // Another request holds the order: a payment is being charged.
            return new WP_REST_Response([
                'code'    => 'impera_tagada_busy',
                'message' => $e->getErrorMessage(),
            ], 409);
        } catch (Throwable $e) {
            $logger->error(sprintf('Card frame link: %s | wc=%d', $e->getMessage(), $order->get_id()));
            return self::unavailable('impera_tagada_no_proxy_domain');
        }
    }

    /**
     * The order keeps the domain it was given while that domain is still
     * active and keyed; otherwise the rotation's current one.
     */
    private function domainFor(string $stored): ?Domain
    {
        if ($stored !== '') {
            $domain = ImperaMain::resolve(WpDbDomainRepository::class)->findByDomain($stored);

            if ($domain !== null && $domain->getIsActive() && $domain->hasKey()) {
                return $domain;
            }
        }

        $domain = ImperaMain::resolve(DomainRotationService::class)->getCurrentlyUsedDomain();

        return $domain->hasKey() ? $domain : null;
    }

    public function permissionCallback(WP_REST_Request $request): bool
    {
        return true;
    }

    /**
     * A headless storefront has no logged-in user and so no `wp_rest` nonce:
     * the default middleware would answer every call with 403.
     */
    public function globalPermissionMiddleware(): array
    {
        return [];
    }

    private static function notFound(): WP_REST_Response
    {
        return new WP_REST_Response([
            'code'    => 'impera_tagada_order_not_found',
            'message' => 'The order cannot be paid by card.',
        ], 404);
    }

    private static function unavailable(string $code): WP_REST_Response
    {
        return new WP_REST_Response([
            'code'    => $code,
            'message' => 'Card payment is not available right now.',
        ], 503);
    }
}

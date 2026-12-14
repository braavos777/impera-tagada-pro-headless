<?php

/**
 * @author Artem <gammaironak@gmail.com>
 */
declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\PaymentGateway\Hooks;

use ImperaTagadaProHeadless\Core\Config\MetaKey;
use ImperaTagadaProHeadless\Core\Config\SessionKey;
use ImperaTagadaProHeadless\Core\ImperaMain;
use ImperaTagadaProHeadless\Modules\PaymentGateway\UseCases\PaymentReconciler;
use ImperaTagadaProHeadless\Modules\PaymentGateway\WcGatewaySettings;
use Throwable;
use WC_Order;

/**
 * The buyer back from a bank redirect (3-D Secure). Tagada returned them to
 * the proxy, the proxy to OrderParts::buildReturnUrl() - this site with the
 * return flag, the order id and its key.
 *
 * The order is checked with the proxy once, then the buyer goes on to the
 * storefront's return page (setting "Storefront return URL", order + key
 * added), which keeps reading the status; without one, to the WordPress
 * order-received page. A wrong order or key leads to the home page.
 */
final class BankReturn
{
    private const ORDER_KEY_PATTERN = '/^wc_order_[A-Za-z0-9]{1,64}$/';

    public static function register(): void
    {
        add_action('template_redirect', [self::class, 'handle'], 5);
    }

    public static function handle(): void
    {
        $config = ImperaMain::config();

        if (($_GET[$config->session(SessionKey::ReturnFlag)] ?? '') !== '1') {
            return;
        }

        $logger   = ImperaMain::logger();
        $orderId  = absint(wp_unslash($_GET['wc_order_id'] ?? 0));
        $orderKey = sanitize_text_field(wp_unslash((string) ($_GET['order_key'] ?? '')));
        $order    = $orderId > 0 ? wc_get_order($orderId) : null;

        if (
            !$order instanceof WC_Order
            || preg_match(self::ORDER_KEY_PATTERN, $orderKey) !== 1
            || !hash_equals((string) $order->get_order_key(), $orderKey)
            || $order->get_payment_method() !== $config->gatewayId
        ) {
            $logger->warn(sprintf('3DS return refused: unknown order or wrong order key | wc=%d', $orderId));
            self::go(home_url('/'));
        }

        if (!$order->is_paid() && $order->has_status(['pending', 'on-hold']) && (string) $order->get_meta($config->meta(MetaKey::AttemptId)) !== '') {
            try {
                ImperaMain::resolve(PaymentReconciler::class)->reconcile($orderId, 0, false);
            } catch (Throwable $e) {
                $logger->warn(sprintf('3DS return: the proxy could not be asked (%s) | wc=%d', $e->getMessage(), $orderId));
            }

            $order = wc_get_order($orderId) ?: $order;
        }

        $logger->info(sprintf('3DS return: buyer back from the bank, order %s | wc=%d', $order->get_status(), $orderId));

        $storefront = trim((string) ImperaMain::resolve(WcGatewaySettings::class)->get('storefront_return_url', ''));

        if (str_starts_with($storefront, 'https://') || str_starts_with($storefront, 'http://localhost')) {
            self::go(add_query_arg(['order' => $orderId, 'key' => $orderKey], $storefront));
        }

        self::go($order->get_checkout_order_received_url());
    }

    /**
     * No Referer: the next site does not learn where the buyer came from.
     */
    private static function go(string $url): never
    {
        nocache_headers();
        header('Referrer-Policy: no-referrer');
        wp_redirect($url);
        exit;
    }
}

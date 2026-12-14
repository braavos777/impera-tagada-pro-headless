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
use ImperaTagadaProHeadless\Modules\PaymentGateway\UseCases\PaymentReconciler;
use Throwable;
use WC_Order;
use WP_REST_Request;
use WP_REST_Response;

/**
 * POST /order/status {order_id, order_key} - the headless storefront asks
 * where the card payment of its order stands after a 3-D Secure step (in the
 * card form, or back from a bank redirect).
 *
 * Answers {status: paid | failed | pending}. A pending order is checked with
 * the proxy right away (PaymentReconciler, one-off), at most once every
 * THROTTLE seconds per order - the storefront polls.
 *
 * Public like /card/frame-link (no WP user, no nonce): the order is addressed
 * by its id AND its order key, and every refusal looks the same.
 */
final class OrderStatusRoute extends AbstractRoute
{
    public const BASE_URL = '/order/status';

    private const ORDER_KEY_PATTERN = '/^wc_order_[A-Za-z0-9]{1,64}$/';

    private const THROTTLE = 4;

    public function defineActions(): array
    {
        return [
            Action::post(self::BASE_URL, [$this, 'status']),
        ];
    }

    public function status(WP_REST_Request $request): WP_REST_Response
    {
        $logger   = ImperaMain::logger();
        $config   = ImperaMain::config();
        $orderId  = Utils::parseInteger($request->get_param('order_id'), 0) ?? 0;
        $orderKey = $request->get_param('order_key');
        $orderKey = is_string($orderKey) ? trim($orderKey) : '';
        $order    = $orderId > 0 ? wc_get_order($orderId) : null;

        if (
            !$order instanceof WC_Order
            || preg_match(self::ORDER_KEY_PATTERN, $orderKey) !== 1
            || !hash_equals((string) $order->get_order_key(), $orderKey)
            || $order->get_payment_method() !== $config->gatewayId
        ) {
            $logger->warn(sprintf('3DS status poll refused: unknown order or wrong order key | wc=%d', $orderId));

            return new WP_REST_Response(['code' => 'impera_tagada_order_not_found', 'message' => 'Order not found.'], 404);
        }

        $status = self::statusOf($order);

        if ($status === 'pending' && (string) $order->get_meta($config->meta(MetaKey::AttemptId)) !== '' && $this->due($orderId)) {
            try {
                ImperaMain::resolve(PaymentReconciler::class)->reconcile($orderId, 0, false);
            } catch (Throwable $e) {
                $logger->warn(sprintf('3DS status poll: the proxy could not be asked (%s) | wc=%d', $e->getMessage(), $orderId));
            }

            $order  = wc_get_order($orderId) ?: $order;
            $status = self::statusOf($order);

            if ($status !== 'pending') {
                $logger->info(sprintf('3DS result applied: %s | wc=%d', $status, $orderId));
            }
        }

        $logger->debug(sprintf('3DS status poll: %s (order %s) | wc=%d', $status, $order->get_status(), $orderId));

        $response = new WP_REST_Response([
            'status'       => $status,
            'order_status' => $order->get_status(),
        ], 200);
        $response->header('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * paid | failed | pending, as the storefront acts on it.
     */
    private static function statusOf(WC_Order $order): string
    {
        if ($order->is_paid() || $order->has_status(['refunded'])) {
            return 'paid';
        }

        if ($order->has_status(['failed', 'cancelled'])) {
            return 'failed';
        }

        return 'pending';
    }

    /**
     * One proxy check per order per THROTTLE seconds, whoever polls.
     */
    private function due(int $orderId): bool
    {
        $key = 'impera_tg_hl_poll_' . $orderId;

        if (get_transient($key) !== false) {
            return false;
        }

        set_transient($key, 1, self::THROTTLE);

        return true;
    }

    public function permissionCallback(WP_REST_Request $request): bool
    {
        return true;
    }

    /**
     * A headless storefront has no logged-in user and so no `wp_rest` nonce.
     */
    public function globalPermissionMiddleware(): array
    {
        return [];
    }
}

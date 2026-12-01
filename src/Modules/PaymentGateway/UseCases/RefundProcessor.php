<?php

/**
 * @author Artem <gammaironak@gmail.com>
 */
declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\PaymentGateway\UseCases;

use ImperaTagadaProHeadless\Core\Config\MetaKey;
use ImperaTagadaProHeadless\Core\Config\PluginConfig;
use ImperaTagadaProHeadless\Core\Contract\LoggerInterface;
use ImperaTagadaProHeadless\Core\ImperaMain;
use ImperaTagadaProHeadless\Core\Support\Calculator;
use ImperaTagadaProHeadless\Core\Support\Utils;
use ImperaTagadaProHeadless\Modules\PaymentGateway\Exceptions\ProxyRequestException;
use ImperaTagadaProHeadless\Modules\PaymentGateway\Exceptions\RefundProcessException;
use ImperaTagadaProHeadless\Modules\PaymentGateway\Proxy\ProxyClient;
use ImperaTagadaProHeadless\Modules\PaymentGateway\Responses\ProxyPaymentResponse;
use Throwable;
use WC_Order;

/**
 * A refund asked for in the WooCommerce admin (PaymentGateway::process_refund).
 *
 * WooCommerce has already saved its refund object when this runs and deletes
 * it again when this throws - so "succeeded" and "refused" are both final
 * here. The only open case is an answer lost after the refund was sent: the
 * WC refund is dropped, and a status check RECHECK_DELAY later brings in
 * whatever Tagada actually refunded (ApplyPaymentResult reflects refunds made
 * anywhere - here, in the Tagada dashboard, or lost on the way).
 *
 * The order talks to the proxy that took its payment (MetaKey::ProxyDomain),
 * with that domain's key, whatever the domain's status in the pool now.
 */
final class RefundProcessor
{
    private const RECHECK_DELAY = 120;

    public function __construct(
        private readonly PluginConfig $config,
        private readonly ProxyClient $proxyClient,
        private readonly ApplyPaymentResult $applier,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function hook(): string
    {
        return ltrim(ImperaMain::config()->keyPrefix, '_') . '_refund_recheck';
    }

    public static function register(): void
    {
        add_action(self::hook(), static function ($orderId): void {
            ImperaMain::resolve(self::class)->recheck((int) $orderId);
        });
    }

    /**
     * Whether the order carries everything a refund needs.
     */
    public function canRefund(WC_Order $order): bool
    {
        return $order->get_payment_method() === $this->config->gatewayId
            && $this->meta($order, MetaKey::TransactionId) !== ''
            && $this->meta($order, MetaKey::AttemptId) !== ''
            && $this->meta($order, MetaKey::ProxyDomain) !== ''
            && in_array($this->meta($order, MetaKey::Mode), ['test', 'live'], true);
    }

    /**
     * @return string the Tagada refund id ('' when Tagada named none)
     *
     * @throws RefundProcessException with a message for the admin - nothing was refunded,
     *                                or (outcome unknown) a recheck is scheduled
     */
    public function process(WC_Order $order, float|string|null $amount, string $reason = ''): string
    {
        if (!$this->canRefund($order)) {
            throw new RefundProcessException('This order has no Tagada payment to refund (transaction, attempt, proxy or mode missing).');
        }

        $currency    = strtoupper((string) $order->get_currency());
        $amountMinor = Calculator::toMinor((string) $amount, $currency);

        if ($amountMinor <= 0) {
            throw new RefundProcessException('Enter a refund amount greater than zero.');
        }

        $transactionId = $this->meta($order, MetaKey::TransactionId);
        $proxyDomain   = $this->meta($order, MetaKey::ProxyDomain);
        $ids           = sprintf('pp=%s wc=%d proxy=%s', $transactionId, $order->get_id(), $proxyDomain);
        $decimal       = Calculator::fromMinor($amountMinor, $currency);

        $this->logger->info(sprintf('Refund requested: %s %s | %s', $decimal, $currency, $ids));

        try {
            $answer = $this->proxyClient->refund($proxyDomain, [
                'mode'           => $this->meta($order, MetaKey::Mode),
                'merchant_site'  => Utils::homeDomain(),
                'wc_order_id'    => $order->get_id(),
                'attempt_id'     => $this->meta($order, MetaKey::AttemptId),
                'transaction_id' => $transactionId,
                'amount'         => $decimal,
                'currency'       => $currency,
                'reason'         => mb_substr(wp_strip_all_tags($reason), 0, 200),
            ]);
        } catch (ProxyRequestException $e) {
            $status = $e->getHttpStatus();

            // Sent, and no word back: Tagada may have refunded.
            if ($status === 0 || $status >= 500) {
                $this->scheduleRecheck($order->get_id());

                $note = sprintf(
                    'Tagada refund of %s %s: the outcome is not known (%s). The refund is NOT recorded here; the payment is checked again in a few minutes and any refund Tagada made is added automatically. Do not repeat the refund before that - check the Tagada dashboard.',
                    $decimal,
                    $currency,
                    $e->getErrorCode() !== '' ? $e->getErrorCode() : 'no answer'
                );

                $order->add_order_note($note);
                $this->logger->error(sprintf('Refund outcome unknown: %s | %s', $e->getMessage(), $ids));

                throw new RefundProcessException($note, 0, $e);
            }

            $message = (string) ($e->body['error_message'] ?? '');

            $this->logger->warn(sprintf('Refund refused by the proxy (HTTP %d %s): %s | %s', $status, $e->getErrorCode(), $message, $ids));

            throw new RefundProcessException(sprintf(
                'Tagada refund refused: %s',
                $message !== '' ? $message : sprintf('HTTP %d %s', $status, $e->getErrorCode())
            ), 0, $e);
        }

        if (($answer['success'] ?? false) !== true) {
            $message = (string) ($answer['error_message'] ?? 'Tagada did not complete the refund.');

            $this->logger->warn(sprintf('Refund declined: %s | %s', $message, $ids));

            throw new RefundProcessException('Tagada refund declined: ' . $message);
        }

        $refundId = is_scalar($answer['refund_id'] ?? null) ? (string) $answer['refund_id'] : '';

        // Tagada caps a refund at what is left of the payment instead of
        // refusing it; WooCommerce has recorded the amount asked for.
        $actual = is_int($answer['refundAmountMinor'] ?? null) && $answer['refundAmountMinor'] > 0 ? $answer['refundAmountMinor'] : $amountMinor;

        if ($actual !== $amountMinor) {
            $note = sprintf(
                'Tagada refunded %s %s, not the %s %s asked for - correct the WooCommerce refund by hand.',
                Calculator::fromMinor($actual, $currency),
                $currency,
                $decimal,
                $currency
            );

            $order->add_order_note($note);
            $this->logger->error(sprintf('%s | %s', $note, $ids));
        }

        $order->update_meta_data($this->config->meta(MetaKey::RefundId), $refundId);
        $order->update_meta_data($this->config->meta(MetaKey::RefundUser), (string) get_current_user_id());
        $order->add_order_note(sprintf(
            'Tagada refund %s: %s %s (%s). Refunded in total: %s %s.%s',
            $refundId !== '' ? $refundId : '-',
            $decimal,
            $currency,
            (string) ($answer['refund_status'] ?? 'succeeded'),
            is_numeric($answer['refundedAmountMinor'] ?? null) ? Calculator::fromMinor((int) $answer['refundedAmountMinor'], $currency) : '?',
            $currency,
            $reason !== '' ? ' Reason: ' . wp_strip_all_tags($reason) : ''
        ));
        $order->save();

        $this->logger->info(sprintf('Refund done: %s %s, refund %s (%s) | %s', $decimal, $currency, $refundId !== '' ? $refundId : '-', (string) ($answer['refund_status'] ?? ''), $ids));

        return $refundId;
    }

    /**
     * After a lost answer: asks the proxy for the payment (its refunded total
     * included) and lets ApplyPaymentResult add what is missing.
     */
    public function recheck(int $orderId): void
    {
        $order = wc_get_order($orderId);

        if (!$order instanceof WC_Order || !$this->canRefund($order)) {
            return;
        }

        try {
            $body = $this->proxyClient->paymentStatus($this->meta($order, MetaKey::ProxyDomain), [
                'mode'          => $this->meta($order, MetaKey::Mode),
                'merchant_site' => Utils::homeDomain(),
                'wc_order_id'   => $order->get_id(),
                'attempt_id'    => $this->meta($order, MetaKey::AttemptId),
            ]);

            $applied = $this->applier->apply($order->get_id(), ProxyPaymentResponse::fromProxyResponse($body), ApplyPaymentResult::SOURCE_REFUND_CHECK);

            $this->logger->info(sprintf('Refund recheck: %s | wc=%d', $applied['outcome'], $order->get_id()));
        } catch (Throwable $e) {
            $note = sprintf('Tagada refund recheck failed (%s) - compare the refunds with the Tagada dashboard by hand.', $e->getMessage());

            $order->add_order_note($note);
            $this->logger->error(sprintf('%s | wc=%d', $note, $order->get_id()));
        }
    }

    private function scheduleRecheck(int $orderId): void
    {
        $when = time() + self::RECHECK_DELAY;

        if (function_exists('as_schedule_single_action')) {
            as_schedule_single_action($when, self::hook(), [$orderId], $this->config->slug);

            return;
        }

        wp_schedule_single_event($when, self::hook(), [$orderId]);
    }

    private function meta(WC_Order $order, MetaKey $key): string
    {
        return (string) $order->get_meta($this->config->meta($key));
    }
}

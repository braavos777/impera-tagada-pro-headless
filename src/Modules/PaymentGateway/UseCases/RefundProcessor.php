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
 * here. The open case is an answer lost or unusable after the refund was sent
 * (no answer, 5xx, a 2xx that is not signed JSON): the WC refund is dropped and
 * the order is LOCKED for refunds (MetaKey::RefundPending) until a status check
 * has brought in whatever Tagada actually refunded (ApplyPaymentResult reflects
 * refunds made anywhere - here, in the Tagada dashboard, or lost on the way).
 * Only a successful check lifts the lock; there is no way around it.
 *
 * Tagada may also accept a refund and finish it later (the proxy answers
 * refund_pending when it did not finish in time): the same lock, but the
 * scheduled checks lift it only once Tagada's refunded total includes that
 * refund. The order action lifts it regardless - the way out when Tagada
 * dropped the refund.
 *
 * The proxy is also told what the shop believes Tagada has refunded so far
 * (refunded_minor_known) and refuses with 409 refund_out_of_sync when Tagada
 * says otherwise - a second click after a lost answer is caught there even if
 * the lock was got rid of.
 *
 * The order talks to the proxy that took its payment (MetaKey::ProxyDomain),
 * with that domain's key, whatever the domain's status in the pool now.
 */
final class RefundProcessor
{
    /** Status checks after an unknown outcome: 2 min, 10 min, 1 h, 6 h, 24 h. */
    private const RECHECK_DELAYS = [120, 600, 3600, 21600, 86400];

    /** A refund "sending" longer than this died with its request (fatal, killed worker). */
    private const STALE_SENDING = 600;

    /** After refund_out_of_sync: the WC refund of the refused click is gone by then. */
    private const OUT_OF_SYNC_DELAY = 60;

    private const LOCK_TIMEOUT = 10;

    private const STATE_SENDING = 'sending';

    private const STATE_UNKNOWN = 'unknown';

    /** Accepted by Tagada, not finished yet. */
    private const STATE_PENDING = 'pending';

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

    /**
     * The order action "Re-check Tagada refunds".
     */
    public static function orderAction(): string
    {
        return ltrim(ImperaMain::config()->keyPrefix, '_') . '_refund_recheck_now';
    }

    public static function register(): void
    {
        add_action(self::hook(), static function ($orderId): void {
            ImperaMain::resolve(self::class)->recheck((int) $orderId);
        });

        add_filter('woocommerce_order_actions', static function ($actions, $order = null) {
            if (is_array($actions) && $order instanceof WC_Order && ImperaMain::resolve(self::class)->hasPayment($order)) {
                $actions[self::orderAction()] = 'Re-check Tagada refunds';
            }

            return $actions;
        }, 10, 2);

        add_action('woocommerce_order_action_' . self::orderAction(), static function ($order): void {
            if ($order instanceof WC_Order) {
                ImperaMain::resolve(self::class)->recheck($order->get_id(), true);
            }
        });
    }

    /**
     * Whether the order carries everything a refund needs and no earlier
     * refund is still unaccounted for.
     */
    public function canRefund(WC_Order $order): bool
    {
        return $this->hasPayment($order) && $this->pending($order) === null;
    }

    /**
     * Whether the order carries a Tagada payment the proxy can be asked about.
     */
    public function hasPayment(WC_Order $order): bool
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
     *                                or (outcome unknown) the order is locked and a recheck is scheduled
     */
    public function process(WC_Order $order, float|string|null $amount, string $reason = ''): string
    {
        if (!$this->hasPayment($order)) {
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

        // WooCommerce saved this refund before calling us: what Tagada should
        // already have refunded is everything recorded except this one.
        $known = $this->recordedRefundsMinor($order->get_id(), $currency) - $amountMinor;

        if ($known < 0) {
            $this->logger->error(sprintf('Refund refused: the refunds recorded on the order (%d) do not include this one (%d) | %s', $known + $amountMinor, $amountMinor, $ids));

            throw new RefundProcessException('The refunds recorded on this order could not be read - nothing was sent to Tagada. Reload the order and try again.');
        }

        $order = $this->claim($order, $amountMinor, $ids);

        $this->logger->info(sprintf('Refund requested: %s %s (refunded before: %d) | %s', $decimal, $currency, $known, $ids));

        try {
            $answer = $this->proxyClient->refund($proxyDomain, [
                'mode'                 => $this->meta($order, MetaKey::Mode),
                'merchant_site'        => Utils::homeDomain(),
                'wc_order_id'          => $order->get_id(),
                'attempt_id'           => $this->meta($order, MetaKey::AttemptId),
                'transaction_id'       => $transactionId,
                'amount'               => $decimal,
                'currency'             => $currency,
                'refunded_minor_known' => $known,
                'reason'               => mb_substr(wp_strip_all_tags($reason), 0, 200),
            ]);
        } catch (ProxyRequestException $e) {
            $status = $e->getHttpStatus();

            if ($status === 409 && $e->getErrorCode() === 'refund_out_of_sync') {
                $this->outOfSync($order, $e, $known, $currency, $ids);
            }

            if (self::nothingSent($e)) {
                $this->release($order);

                $message = (string) ($e->body['error_message'] ?? '');

                $this->logger->warn(sprintf('Refund refused by the proxy (HTTP %d %s): %s | %s', $status, $e->getErrorCode(), $message, $ids));

                throw new RefundProcessException(sprintf(
                    'Tagada refund refused: %s',
                    $message !== '' ? $message : ($status > 0 ? sprintf('HTTP %d %s', $status, $e->getErrorCode()) : $e->getMessage())
                ), 0, $e);
            }

            $why = $e->getErrorCode() !== '' ? $e->getErrorCode() : ($status === 0 ? 'no answer' : ($status < 300 ? 'unusable answer' : sprintf('HTTP %d', $status)));

            throw $this->unknown($order, $decimal, $currency, $why, $e->getMessage(), $ids, $e);
        } catch (Throwable $e) {
            throw $this->unknown($order, $decimal, $currency, 'unexpected error', $e::class . ': ' . $e->getMessage(), $ids, $e);
        }

        if (($answer['success'] ?? null) === false) {
            $this->release($order);

            $message = (string) ($answer['error_message'] ?? 'Tagada did not complete the refund.');

            $this->logger->warn(sprintf('Refund declined: %s | %s', $message, $ids));

            throw new RefundProcessException('Tagada refund declined: ' . $message);
        }

        if (($answer['success'] ?? null) !== true && ($answer['error_code'] ?? null) === 'refund_pending') {
            throw $this->accepted($order, $amountMinor, $known + $amountMinor, $currency, $ids);
        }

        if (($answer['success'] ?? null) !== true) {
            // Signed, but neither a yes nor a no.
            throw $this->unknown($order, $decimal, $currency, 'unusable answer', 'the answer carries no success flag', $ids);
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

        $order->delete_meta_data($this->config->meta(MetaKey::RefundPending));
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
     * Asks the proxy for the payment (its refunded total included) and lets
     * ApplyPaymentResult add what is missing. A check that went through lifts
     * the refund lock; a failed one is tried again later (scheduled checks) or
     * reported (the order action).
     */
    public function recheck(int $orderId, bool $manual = false): void
    {
        $order = wc_get_order($orderId);

        if (!$order instanceof WC_Order || !$this->hasPayment($order)) {
            return;
        }

        $pending = $this->pending($order);

        // A refund still on its way is not checked: its own answer settles it.
        if ($pending !== null && $pending['state'] === self::STATE_SENDING && !self::isStale($pending)) {
            if ($manual) {
                $order->add_order_note('Tagada refunds not re-checked: a refund is being sent right now - try again in a few minutes.');
            }

            return;
        }

        try {
            $body = $this->proxyClient->paymentStatus($this->meta($order, MetaKey::ProxyDomain), [
                'mode'          => $this->meta($order, MetaKey::Mode),
                'merchant_site' => Utils::homeDomain(),
                'wc_order_id'   => $order->get_id(),
                'attempt_id'    => $this->meta($order, MetaKey::AttemptId),
            ]);

            $response = ProxyPaymentResponse::fromProxyResponse($body);
            $applied  = $this->applier->apply($order->get_id(), $response, ApplyPaymentResult::SOURCE_REFUND_CHECK);

            $this->logger->info(sprintf('Refund recheck: %s | wc=%d', $applied['outcome'], $order->get_id()));

            if ($applied['outcome'] === ApplyPaymentResult::OUTCOME_CONFLICT) {
                throw new \RuntimeException('the payment could not be matched to the order (' . (string) ($applied['reason'] ?? '-') . ')');
            }

            $order   = $this->applier->fresh($order->get_id());
            $pending = $this->pending($order);
            $missing = $pending !== null && $pending['state'] === self::STATE_PENDING && $response->getRefundedAmountMinor() < $pending['expected_minor'];

            if ($missing && !$manual) {
                $this->stillProcessing($order, $pending);

                return;
            }

            if ($pending !== null) {
                $order->delete_meta_data($this->config->meta(MetaKey::RefundPending));
                $order->add_order_note(sprintf(
                    'Tagada refunds checked: the order now shows %s %s refunded, as Tagada does. Refunds through Tagada are possible again.%s',
                    Calculator::fromMinor(Calculator::toMinor((string) $order->get_total_refunded(), strtoupper((string) $order->get_currency())), strtoupper((string) $order->get_currency())),
                    strtoupper((string) $order->get_currency()),
                    $missing ? sprintf(
                        ' The refund of %s %s Tagada accepted earlier has NOT come through: check it in the Tagada dashboard before refunding again.',
                        Calculator::fromMinor($pending['amount_minor'], strtoupper((string) $order->get_currency())),
                        strtoupper((string) $order->get_currency())
                    ) : ''
                ));
                $order->save();
            } elseif ($manual) {
                $order->add_order_note('Tagada refunds checked: nothing was missing.');
            }
        } catch (Throwable $e) {
            $order   = $this->applier->fresh($order->get_id());
            $pending = $this->pending($order);
            $next    = null;

            if ($pending !== null && !$manual) {
                $tries = $pending['tries'] + 1;
                $next  = self::RECHECK_DELAYS[$tries] ?? null;

                $pending['tries'] = $tries;
                $order->update_meta_data($this->config->meta(MetaKey::RefundPending), $pending);
                $order->save();

                if ($next !== null) {
                    $this->scheduleRecheck($order->get_id(), $next);
                }
            }

            $note = sprintf(
                'Tagada refund recheck failed (%s).%s',
                $e->getMessage(),
                $pending === null
                    ? ' Compare the refunds with the Tagada dashboard by hand.'
                    : ($next !== null
                        ? sprintf(' Refunds through Tagada stay locked; the next check runs in %d min.', intdiv($next, 60))
                        : ' Refunds through Tagada stay locked: compare with the Tagada dashboard, then run the order action "Re-check Tagada refunds".')
            );

            $order->add_order_note($note);
            $this->logger->error(sprintf('%s | wc=%d', $note, $order->get_id()));
        }
    }

    /**
     * Marks the order "refund being sent" - atomically, so two admins (or two
     * tabs) cannot both pass. A refund lock already there stops this one.
     *
     * @throws RefundProcessException
     */
    private function claim(WC_Order $order, int $amountMinor, string $ids): WC_Order
    {
        global $wpdb;

        $lock = ltrim($this->config->keyPrefix, '_') . '_refund_' . $order->get_id();

        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_TIMEOUT)) !== 1) {
            throw new RefundProcessException('Another refund of this order is being processed - nothing was sent to Tagada. Reload the order and check its refunds.');
        }

        try {
            $fresh   = $this->applier->fresh($order->get_id());
            $pending = $this->pending($fresh);

            if ($pending !== null) {
                $this->logger->warn(sprintf('Refund refused: an earlier refund (%d) is not accounted for yet (%s) | %s', $pending['amount_minor'], $pending['state'], $ids));

                throw new RefundProcessException(sprintf(
                    'An earlier Tagada refund of %s %s is not accounted for yet - nothing was sent. Do not refund again: the payment is checked automatically, or run the order action "Re-check Tagada refunds".',
                    Calculator::fromMinor($pending['amount_minor'], strtoupper((string) $fresh->get_currency())),
                    strtoupper((string) $fresh->get_currency())
                ));
            }

            $fresh->update_meta_data($this->config->meta(MetaKey::RefundPending), [
                'state'        => self::STATE_SENDING,
                'amount_minor' => $amountMinor,
                'at'           => time(),
                'tries'        => 0,
            ]);
            $fresh->save();

            return $fresh;
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /**
     * Nothing reached Tagada: the lock goes.
     */
    private function release(WC_Order $order): void
    {
        $order->delete_meta_data($this->config->meta(MetaKey::RefundPending));
        $order->save();
    }

    /**
     * The refund was sent and its outcome is not known: the lock stays, a
     * status check is scheduled, the admin is told not to repeat it.
     */
    private function unknown(WC_Order $order, string $decimal, string $currency, string $why, string $detail, string $ids, ?Throwable $previous = null): RefundProcessException
    {
        try {
            $pending = $this->pending($order) ?? ['amount_minor' => Calculator::toMinor($decimal, $currency), 'at' => time(), 'tries' => 0];

            $pending['state'] = self::STATE_UNKNOWN;
            $pending['tries'] = 0;

            $order->update_meta_data($this->config->meta(MetaKey::RefundPending), $pending);

            $note = sprintf(
                'Tagada refund of %s %s: the outcome is not known (%s). The refund is NOT recorded here and refunds through Tagada are LOCKED for this order; the payment is checked again in a few minutes and any refund Tagada made is added automatically. Do not refund this amount another way - check the Tagada dashboard.',
                $decimal,
                $currency,
                $why
            );

            $order->add_order_note($note);
            $order->save();

            $this->scheduleRecheck($order->get_id(), self::RECHECK_DELAYS[0]);
        } catch (Throwable $e) {
            $note = sprintf('Tagada refund of %s %s: the outcome is not known (%s). Refunds through Tagada stay locked - check the Tagada dashboard.', $decimal, $currency, $why);

            $this->logger->error(sprintf('Refund: the unknown outcome could not be recorded (%s) | %s', $e->getMessage(), $ids));
        }

        $this->logger->error(sprintf('Refund outcome unknown (%s): %s | %s', $why, $detail, $ids));

        return new RefundProcessException($note, 0, $previous);
    }

    /**
     * Tagada accepted the refund and has not finished it: the lock stays until
     * a check finds Tagada's refunded total at $expectedMinor.
     */
    private function accepted(WC_Order $order, int $amountMinor, int $expectedMinor, string $currency, string $ids): RefundProcessException
    {
        $note = sprintf(
            'Tagada accepted the refund of %s %s and is still processing it. It will be added to this order automatically once completed. Do not refund again.',
            Calculator::fromMinor($amountMinor, $currency),
            $currency
        );

        $order->update_meta_data($this->config->meta(MetaKey::RefundPending), [
            'state'          => self::STATE_PENDING,
            'amount_minor'   => $amountMinor,
            'expected_minor' => $expectedMinor,
            'at'             => time(),
            'tries'          => 0,
        ]);
        $order->add_order_note($note);
        $order->save();

        $this->scheduleRecheck($order->get_id(), self::RECHECK_DELAYS[0]);

        $this->logger->warn(sprintf('Refund pending at Tagada: %d, refunded total expected %d | %s', $amountMinor, $expectedMinor, $ids));

        return new RefundProcessException($note);
    }

    /**
     * A scheduled check found the accepted refund still not in Tagada's total:
     * the lock stays, the next check is scheduled while there is one left.
     *
     * @param array{state: string, amount_minor: int, expected_minor: int, at: int, tries: int} $pending
     */
    private function stillProcessing(WC_Order $order, array $pending): void
    {
        $currency = strtoupper((string) $order->get_currency());
        $next     = self::RECHECK_DELAYS[++$pending['tries']] ?? null;

        $note = sprintf(
            'Tagada is still processing the refund of %s %s; refunds through Tagada stay locked. %s',
            Calculator::fromMinor($pending['amount_minor'], $currency),
            $currency,
            $next !== null
                ? sprintf('The next check runs in %d min.', intdiv($next, 60))
                : 'No more automatic checks: look the refund up in the Tagada dashboard, then run the order action "Re-check Tagada refunds".'
        );

        $order->update_meta_data($this->config->meta(MetaKey::RefundPending), $pending);
        $order->add_order_note($note);
        $order->save();

        if ($next !== null) {
            $this->scheduleRecheck($order->get_id(), $next);
        }

        $this->logger->warn(sprintf('%s | wc=%d', $note, $order->get_id()));
    }

    /**
     * Tagada's refunded total is not what the order shows - typically a refund
     * whose answer was lost. Nothing was sent. The order stays locked and is
     * brought up to date by a status check shortly - not now: the WC refund of
     * this very click still exists until WooCommerce deletes it after this
     * throws, and would hide what is missing. Then the admin decides whether a
     * refund is still due.
     *
     * @throws RefundProcessException always
     */
    private function outOfSync(WC_Order $order, ProxyRequestException $e, int $known, string $currency, string $ids): never
    {
        $tagada = is_int($e->body['refundedAmountMinor'] ?? null) ? $e->body['refundedAmountMinor'] : null;

        $this->logger->warn(sprintf('Refund refused: out of sync, the shop knows %d, Tagada has %s | %s', $known, $tagada !== null ? (string) $tagada : '?', $ids));

        $pending          = $this->pending($order) ?? ['amount_minor' => 0, 'at' => time(), 'tries' => 0];
        $pending['state'] = self::STATE_UNKNOWN;
        $pending['tries'] = 0;

        $order->update_meta_data($this->config->meta(MetaKey::RefundPending), $pending);
        $order->save();

        $this->scheduleRecheck($order->get_id(), self::OUT_OF_SYNC_DELAY);

        $message = sprintf(
            'Nothing was refunded: Tagada already shows %s %s refunded, this order shows %s %s. Refunds through Tagada are locked until the order is brought up to date from Tagada (automatically within a few minutes, or the order action "Re-check Tagada refunds"); then refund again only if money is still due.%s',
            $tagada !== null ? Calculator::fromMinor($tagada, $currency) : '?',
            $currency,
            Calculator::fromMinor($known, $currency),
            $currency,
            $tagada !== null && $tagada < $known ? ' (The order has refunds that were not made in Tagada; refund the rest in the Tagada dashboard.)' : ''
        );

        $order->add_order_note($message);

        throw new RefundProcessException($message, 0, $e);
    }

    /**
     * True when the proxy did not act on the request: it was never sent, or
     * the answer is a 4xx refusal (the proxy - or WordPress / a firewall in
     * front of it - turned it away before Tagada was asked). 408 and 429 may
     * come from anything in between, after the proxy got the request.
     */
    private static function nothingSent(ProxyRequestException $e): bool
    {
        $status = $e->getHttpStatus();

        return !$e->sent || ($status >= 400 && $status < 500 && !in_array($status, [408, 429], true));
    }

    /**
     * Sum of the WC refunds of the order, read from the database (the cached
     * total may predate the refund WooCommerce has just saved).
     */
    private function recordedRefundsMinor(int $orderId, string $currency): int
    {
        $refunds = wc_get_orders([
            'type'   => 'shop_order_refund',
            'parent' => $orderId,
            'limit'  => -1,
            'status' => 'any',
        ]);

        $total = 0;

        foreach (is_array($refunds) ? $refunds : [] as $refund) {
            $total += Calculator::toMinor((string) $refund->get_amount(), $currency);
        }

        return $total;
    }

    /**
     * @return array{state: string, amount_minor: int, expected_minor: int, at: int, tries: int}|null
     */
    private function pending(WC_Order $order): ?array
    {
        $value = $order->get_meta($this->config->meta(MetaKey::RefundPending));

        if (!is_array($value) || $value === []) {
            return null;
        }

        return [
            'state'          => (string) ($value['state'] ?? self::STATE_UNKNOWN),
            'amount_minor'   => (int) ($value['amount_minor'] ?? 0),
            // Only for STATE_PENDING: Tagada's refunded total once it is done.
            'expected_minor' => (int) ($value['expected_minor'] ?? 0),
            'at'             => (int) ($value['at'] ?? 0),
            'tries'          => (int) ($value['tries'] ?? 0),
        ];
    }

    private static function isStale(array $pending): bool
    {
        return time() - $pending['at'] > self::STALE_SENDING;
    }

    private function scheduleRecheck(int $orderId, int $delay): void
    {
        $when = time() + $delay;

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

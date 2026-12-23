<?php

/**
 * @author Artem <gammaironak@gmail.com>
 */
declare(strict_types=1);

namespace ImperaTagadaProHeadless\Core\Config;

/**
 * WC order meta keys, stored as the suffix only.
 *
 * The plugin prefix cannot live here: enum case values must be compile-time
 * constant expressions, so `case OrderId = PREFIX . '_order_id'` is not valid
 * PHP. Keeping only the suffix is what makes this file portable as is — the
 * prefix comes from PluginConfig::meta().
 */
enum MetaKey: string
{
    case ProxyDomain   = 'proxy_domain';

    case OrderId       = 'order_id';

    case TransactionId = 'transaction_id';

    case RefundId      = 'refund_id';

    case GrossAmount   = 'gross_amount';

    case PaymentSource = 'payment_source';

    case PaymentFlow   = 'payment_flow';

    case Test          = 'test';

    case RefundUser    = 'refund_user';

    /** The proxy status last applied (ProxyPaymentResponse::STATUS_*). */
    case PaymentStatus = 'payment_status';

    /** Who confirmed the payment first (ApplyPaymentResult::SOURCE_*) and when. */
    case PaidSource    = 'paid_source';

    /** The shop's current payment attempt (32 hex), bound on the proxy to one Tagada payment. */
    case AttemptId     = 'attempt_id';

    /** test | live - of the attempt, from the server setting, never the browser's. */
    case Mode          = 'mode';

    /** Set once the paid amount counted towards the proxy domain's rotation. */
    case TurnoverCounted = 'turnover_counted';

    /** Set while the outcome of the attempt is not known (PaymentReconciler). */
    case Unknown       = 'payment_unknown';

    /**
     * Set while a refund sent to Tagada is not accounted for (RefundProcessor):
     * {state: sending|unknown|pending, amount_minor, expected_minor, at, tries}.
     * No refund through Tagada while it is there; only a successful status
     * check lifts it - for "pending" one that finds the refund done.
     */
    case RefundPending = 'refund_pending';

    /** The card form URL issued for this order by /card/frame-link (on the proxy in proxy_domain). */
    case FrameUrl      = 'frame_url';
}

<?php

/**
 * @author Artem <gammaironak@gmail.com>
 */
declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\PaymentGateway\PaymentMethod;

use ImperaTagadaProHeadless\Modules\PaymentGateway\Exceptions\PaymentProcessException;
use ImperaTagadaProHeadless\Modules\PaymentGateway\PaymentMethod\Enums\PaymentMethod;
use ImperaTagadaProHeadless\Modules\PaymentGateway\Responses\ProcessPaymentResponse;
use WC_Order;

/**
 * Common type of the checkout-flow services the WooCommerce gateway delegates to.
 */
interface PaymentMethodInterface
{
    public function method(): PaymentMethod;

    /**
     * Starts the payment for an order. $externalData carries what the browser
     * posted (tagadaToken, proxyDomain) - untrusted, checked by the flow.
     *
     * @throws PaymentProcessException When the payment cannot be started; its message is shown to the customer.
     */
    public function processPayment(WC_Order $order, string $mode, array $externalData = []): ProcessPaymentResponse;
}

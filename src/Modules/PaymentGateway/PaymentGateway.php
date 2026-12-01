<?php

/**
 * @author Artem <gammaironak@gmail.com>
 */
declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\PaymentGateway;

use ImperaTagadaProHeadless\Core\Config\MetaKey;
use ImperaTagadaProHeadless\Core\Config\PluginConfig;
use ImperaTagadaProHeadless\Core\Contract\LoggerInterface;
use ImperaTagadaProHeadless\Core\ImperaMain;
use ImperaTagadaProHeadless\Core\Support\ShopKey;
use ImperaTagadaProHeadless\Core\Support\Utils;
use ImperaTagadaProHeadless\Core\Support\View;
use ImperaTagadaProHeadless\Modules\PaymentGateway\Hooks\AssetsRegister;
use ImperaTagadaProHeadless\Modules\PaymentGateway\Exceptions\PaymentProcessException;
use ImperaTagadaProHeadless\Modules\PaymentGateway\Exceptions\PaymentUnknownException;
use ImperaTagadaProHeadless\Modules\PaymentGateway\Exceptions\RefundProcessException;
use ImperaTagadaProHeadless\Modules\PaymentGateway\UseCases\RefundProcessor;
use WP_Error;
use ImperaTagadaProHeadless\Modules\PaymentGateway\UseCases\PaymentReconciler;
use ImperaTagadaProHeadless\Modules\PaymentGateway\PaymentMethod\PaymentMethodFactory;
use ImperaTagadaProHeadless\Modules\PaymentGateway\Responses\ProcessPaymentResponse;
use ImperaTagadaProHeadless\Modules\ProxyManager\DomainRotationService;
use Throwable;
use WC_Order;
use WC_Payment_Gateway;

/**
 * The WooCommerce side of the gateway: settings, availability and the
 * process_payment() entry point. The payment itself is left to the checkout
 * flow chosen in the settings (see PaymentMethodFactory), so this class knows
 * nothing about how the proxy is talked to.
 *
 * Built by the container rather than by WooCommerce: WC is handed an instance
 * through `woocommerce_payment_gateways`, which is what lets the constructor
 * take dependencies.
 */
final class PaymentGateway extends WC_Payment_Gateway
{
    private const CONFIG_FILE = __DIR__ . '/config/paypal-gateway-config.php';

    public function __construct(
        public readonly PluginConfig $config,
        public readonly WcGatewaySettings $gatewaySettings,
        public readonly LoggerInterface $logger,
    ) {
        $this->id                 = $config->gatewayId;
        $this->method_title       = 'Tagada Pro Headless';
        $this->method_description = 'Tagada checkout through a rotating pool of proxy domains.';
        $this->has_fields         = true;
        $this->supports           = ['products', 'refunds'];

        $this->init_form_fields();
        $this->init_settings();

        $this->title             = $this->get_option('title');
        $this->description       = $this->get_option('description');
        $this->order_button_text = $this->get_option('checkout_button_content');


        // Enqueue scripts
        $assets = new AssetsRegister($this);
        add_action( 'admin_enqueue_scripts', [$assets, 'registerAdmin'] );
        add_action( 'wp_enqueue_scripts', [$assets, 'registerCheckout'] );

        // Actions
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
        add_action( 'woocommerce_review_order_after_payment', [$this, 'render_iframe'] );//Render Iframe

        if(isset($_GET['pay_for_order'])){
            add_action( 'wp_enqueue_scripts', [$assets, 'registerOrderPay'] );
            add_action('woocommerce_pay_order_after_submit',  [$this, 'render_iframe']);
        }
    }

    public function init_form_fields(): void
    {
        // require, not require_once: the second call would get `true` back instead of the array.
        $fields = require self::CONFIG_FILE;

        $this->form_fields = $fields['payment_fields'] ?? [];
    }

    /**
     * Hidden rather than failing at checkout: an unsupported currency or a
     * pool without an active keyed proxy domain would make every payment
     * fail, so the customer is not offered the method at all.
     */
    public function is_available(): bool
    {
        return parent::is_available()
            && $this->isCurrencySupported()
            && ShopKey::isConfigured();
    }

    /**
     * WcGatewaySettings caches the settings row: without the flush, the notices rendered right after saving
     * would still judge the old values.
     */
    public function process_admin_options(): bool
    {
        $saved = parent::process_admin_options();

        $this->gatewaySettings->flush();

        return $saved;
    }

    public function process_payment($order_id): array
    {
        $order = wc_get_order($order_id);

        if (!$order instanceof WC_Order) {
            $this->logger->error('Payment requested for a missing order.', ['order_id' => $order_id]);
            wc_add_notice('Your order could not be found. Please try again.', 'error');

            return ProcessPaymentResponse::failure()->toArray();
        }

        $reconciler = ImperaMain::resolve(PaymentReconciler::class);

        // Only while the order is still held for it: once someone moved the
        // order on, the flag is history and must not lock the buyer out.
        if ($reconciler->isUnknown($order) && !$order->has_status('on-hold')) {
            $order->delete_meta_data($this->config->meta(MetaKey::Unknown));
            $order->save_meta_data();
        }

        // A payment whose outcome is not known is settled before a new one.
        if ($reconciler->isUnknown($order)) {
            $previous = $reconciler->reconcile($order->get_id(), 0, false);
            $order    = wc_get_order($order_id) ?: $order;

            if ($previous === PaymentReconciler::OUTCOME_CAPTURED) {
                return ProcessPaymentResponse::success($order->get_checkout_order_received_url())->toArray();
            }

            if ($previous === PaymentReconciler::OUTCOME_UNKNOWN) {
                wc_add_notice('Your previous payment for this order is still being verified. Please wait a few minutes before trying again.', 'error');

                return ProcessPaymentResponse::failure()->toArray();
            }
        }

        try {
            // From the settings only: the request has no say in test or live.
            $mode = $this->gatewaySettings->getMode();

            $tagadaToken = $this->postedString($this->id . '-token');

            // Headless, step one: the storefront places the order first
            // (Store API /checkout, no token) and only then asks
            // /card/frame-link for the order's card form. The order waits
            // as pending; the token arrives with the pay-for-order call
            // (Store API /checkout/{id}) and is charged right here.
            if ($tagadaToken === '' && WC()->is_store_api_request() && !$order->is_paid()) {
                $order->add_order_note('Order placed, waiting for the card details.');

                // Not followed by the storefront: it opens the card form instead.
                return ProcessPaymentResponse::success($order->get_checkout_payment_url())->toArray();
            }

            return PaymentMethodFactory::fromSettings($this->gatewaySettings)->processPayment($order, $mode, [
                'tagadaToken' => $tagadaToken,
                // Classic checkout only: the host of the iframe the token came from.
                'proxyDomain' => $this->postedString($this->id . '-proxy'),
            ])->toArray();
        } catch (PaymentProcessException $e) {
            $this->logger->error($e->getMessage(), [
                'order_id' => $order->get_id(),
                'marker'   => $e->getMarker(),
                'previous' => $e->getPrevious()?->getMessage(),
            ]);
            wc_add_notice($e->getErrorMessage(), 'error');
        } catch (PaymentUnknownException $e) {
            // The money may have been taken. Never "failed" - the buyer would
            // pay again. Hold the order and find out in the background.
            $reconciler->markUnknown($order, $e->getMessage(), $e->attemptId, $e->transactionId);

            return ProcessPaymentResponse::success($order->get_checkout_order_received_url())->toArray();
        } catch (Throwable $e) {
            // Throwable, not Exception: a TypeError deep in a flow must not turn the checkout into a fatal.
            $this->logger->error($e->getMessage(), [
                'order_id' => $order->get_id(),
                'trace'    => $e->getTraceAsString(),
            ]);

            // Once an attempt is on the order, its charge may have gone
            // through: verify rather than drop it.
            if ((string) $order->get_meta($this->config->meta(MetaKey::AttemptId)) !== '' && !$order->is_paid()) {
                $reconciler->markUnknown($order, 'unexpected error: ' . $e->getMessage());

                return ProcessPaymentResponse::success($order->get_checkout_order_received_url())->toArray();
            }

            wc_add_notice('The payment could not be started. Please try again or choose another payment method.', 'error');
        }

        return ProcessPaymentResponse::failure()->toArray();
    }

    /**
     * The refund button shows only for an order that carries a Tagada payment.
     */
    public function can_refund_order($order): bool
    {
        return $order instanceof WC_Order
            && $this->supports('refunds')
            && ImperaMain::resolve(RefundProcessor::class)->canRefund($order);
    }

    /**
     * Called by WooCommerce after it saved its refund object; a WP_Error makes
     * it delete that object again, and shows the message to the admin.
     *
     * @return bool|WP_Error
     */
    public function process_refund($order_id, $amount = null, $reason = '')
    {
        $order = wc_get_order($order_id);

        if (!$order instanceof WC_Order) {
            return new WP_Error('tagada_refund_error', 'The order could not be found.');
        }

        try {
            ImperaMain::resolve(RefundProcessor::class)->process($order, $amount, (string) $reason);

            return true;
        } catch (RefundProcessException $e) {
            return new WP_Error('tagada_refund_error', $e->getMessage());
        } catch (Throwable $e) {
            $this->logger->error(sprintf('Refund crashed: %s: %s | wc=%d', $e::class, $e->getMessage(), $order->get_id()), [
                'trace' => $e->getTraceAsString(),
            ]);

            $order->add_order_note('Tagada refund failed with an unexpected error: ' . $e->getMessage() . ' - check the Tagada dashboard before trying again.');

            return new WP_Error('tagada_refund_error', 'The refund could not be processed: ' . $e->getMessage());
        }
    }

    /**
     * Says why the method will not appear at checkout even though it is
     * enabled - otherwise a misconfiguration only shows up as a missing option.
     */
    public function admin_options(): void
    {
        foreach ($this->configurationProblems() as $problem) {
            printf('<div class="notice notice-warning inline"><p>%s</p></div>', wp_kses_post($problem));
        }

        parent::admin_options();
    }


    public function get_icon()
    {
        $icons = $this->gatewaySettings->getCardIcons();

        $icons_str = '';
        if (is_array($icons) && count($icons) > 0) {
            $icons = array_reverse($icons);
            foreach ($icons as $index => $icon) {
                if ($index > 3) break;
                $icons_str = '<img class="impera-payment-icon" src="' . $this->config->url . '/assets/images/icons/' . $icon . '.svg'. '"/>' . $icons_str;
            }
            if (count($icons) > 4) {
                $icons_str = '<img class="impera-payment-icon" src="' . $this->config->url . '/assets/images/icons/' . (count($icons) - 4) . '.svg' . '"/>' . $icons_str;
            }
        }
        else{
            $icons_str .= '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="#545c6b" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"> <rect x="2" y="5" width="20" height="14" rx="2.5"/> <path d="M2 9.5h20"/> <path d="M5.5 15h3.5"/> </svg>';
        }

        return '<div class="impera-payment-icons">' . $icons_str . '</div>';
    }

    public function payment_fields()
    {
        //For custom fields
        View::render('payment-fields', [
            'isPaymentMethodAdvanced'     => $this->gatewaySettings->isPaymentMethodAdvanced(),
            'fields' => [
                $this->id . '-token',//impera_tagada_pro_headless-token
                $this->id . '-proxy',//impera_tagada_pro_headless-proxy
            ]
        ]);
    }

    //Render IFRAME for checkout page
    public function render_iframe() {

        $gateways = WC()->payment_gateways->get_available_payment_gateways();

        if ( empty( $gateways[ $this->id ] ) || $gateways[ $this->id ]->enabled !== 'yes' ) {
            return;
        }

        // The current domain of the rotation, with the key the shop holds for
        // it: without one there is no site token, and the proxy would refuse
        // the form anyway.
        try {
            $proxyFullUrl = Utils::buildFullProxyUrl(
                ImperaMain::resolve(DomainRotationService::class)->getCurrentlyUsedDomain(),
                $this->gatewaySettings->getMode()
            );
        } catch (Throwable $e) {
            $this->logger->error('Card form: ' . $e->getMessage());
            return;
        }

        View::render( 'card-form', [
            'gatewayId'                 => $this->id,
            'pluginSlug'                => $this->config->slug,
            'proxyFullUrl'              => $proxyFullUrl,
            'isPaymentMethodAdvanced'   => $this->gatewaySettings->isPaymentMethodAdvanced(),
            'countGetaways'             => count($gateways)
        ] );

    }

    /**
     * A checkout field as a sanitized string; '' when it is missing or not a
     * scalar (an array sent as `field[]=` would otherwise be a TypeError).
     * No nonce check here: WC_Checkout::process_checkout() has done it already.
     */
    private function postedString(string $key): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        if (!isset($_POST[$key]) || !is_scalar($_POST[$key])) {
            return '';
        }

        return Utils::parseText(wp_unslash($_POST[$key]));
    }

    /**
     * An empty list in the config means no restriction.
     */
    private function isCurrencySupported(): bool
    {
        $currencies = $this->config->availableCurrencies;

        return $currencies === [] || in_array(get_woocommerce_currency(), $currencies, true);
    }

    /**
     * @return string[]
     */
    private function configurationProblems(): array
    {
        $problems = [];

        if (!$this->isCurrencySupported()) {
            $problems[] = sprintf(
                'The store currency <b>%s</b> is not supported by this gateway.',
                esc_html(get_woocommerce_currency())
            );
        }

        if (!ShopKey::isConfigured()) {
            $problems[] = sprintf(
                'The proxy domain pool has no active domain with a shop key: add one on the plugin <a href="%s">settings page</a> with the key issued for this shop on that proxy ("Shop keys").',
                esc_url(admin_url('admin.php?page=' . $this->config->slug))
            );
        }

        return $problems;
    }
}

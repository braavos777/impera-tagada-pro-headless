<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

return [
    'payment_fields' => [
        'enabled'               => [
            'title'       => 'Enable/Disable',
            'label'       => 'Enable Impera Tagada Gateway',
            'type'        => 'checkbox',
            'description' => '',
            'default'     => 'no',
        ],
        'proxy_domains'         => [
            'title'       => 'Proxy domains',
            'type'        => 'title',
            'description' => sprintf(
                'The card form is loaded from, and payments are captured through, a rotating pool of proxy domains. Each domain carries the shop key issued for this shop on that proxy ("Shop keys"). <a href="%s">Manage the proxy domains</a>.',
                esc_url(admin_url('admin.php?page=' . \ImperaTagadaProHeadless\Core\ImperaMain::config()->slug))
            ),
        ],
        'title'                 => [
            'title'       => 'Title',
            'type'        => 'text',
            'description' => 'This controls the title which the user sees during checkout.',
            'default'     => 'Tagada',
            'desc_tip'    => true,
        ],
        'description'           => [
            'title'       => 'Description',
            'type'        => 'textarea',
            'description' => 'This controls the description which the user sees during checkout.',
            'default'     => 'You will be redirected to Tagada to complete your order.',
        ],
        'checkout_button_content' => [
            'title'   => 'Checkout button text',
            'type'    => 'text',
            'default' => 'Continue to Tagada',
        ],
        'checkout_flow'         => [
            'title'       => 'Checkout flow',
            'type'        => 'select',
            'default'     => 'advanced',
            'options'     => [
                'advanced'   => 'Embedded card fields',
            ],
            'description' => '',
        ],
        'test_mode'             => [
            'title'       => 'Test mode',
            'label'       => 'Enable test mode',
            'type'        => 'checkbox',
            'description' => 'Every payment is sent to the proxy with mode=test. Turn it off for real payments.',
            'default'     => 'no',
        ],
        'card_icons' => array(
            'type' => 'multiselect',
            'title' => 'Show payment icons',
            'class' => 'wc-enhanced-select',
            'default' => array('visa', 'mastercard', 'american_express', 'discover', 'diners', 'jcb'),
            'options' => array(
                'visa' => 'Visa',
                'paypal' => 'Paypal',
                'mastercard' => 'MasterCard',
                'jcb' => 'JCB',
                'discover' => 'Discover',
                'diners' => 'Diners Club',
                'american_express' => 'American Express',
            ),
            'desc_tip' => true,
            'description' => 'The selected icons will show customers which credit card brands you accept.',
        ),
        'invoice_prefix'        => [
            'title'       => 'Invoice Prefix',
            'type'        => 'text',
            'description' => 'Prefix added to the order number in the proxy statistics. It is not sent to Tagada as an invoice id — Tagada requires that to be unique across the whole account and rejects a retried payment that reuses one.',
            'default'     => 'WC-',
            'desc_tip'    => true,
        ],
        'storefront_return_url' => [
            'title'       => 'Storefront return URL',
            'type'        => 'text',
            'description' => 'The storefront page a buyer returns to after a bank redirect (3-D Secure), e.g. https://shop.example/checkout/return; order and key are added. It stays on this site: Tagada and the proxy never see it. Empty: the WordPress order page.',
            'default'     => '',
            'desc_tip'    => true,
        ],
        'product_title_setting' => [
            'title'       => 'Overwrite product title',
            'type'        => 'text',
            'description' => 'Applied to each item name in the order description. Supports <b>[order_id]</b>, <b>[last_word]</b>, <b>[keep_original]</b> and <b>[rand_N]</b> (random string of N characters).',
            'default'     => 'Order [order_id] item [rand_7]',
        ]
    ]
];

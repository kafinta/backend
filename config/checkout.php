<?php

return [
    'default_shipping_method' => env('CHECKOUT_DEFAULT_SHIPPING_METHOD', 'standard'),

    'shipping_methods' => [
        'standard' => [
            'id' => 'standard',
            'name' => 'Standard delivery',
            'description' => 'Local delivery in 3-5 business days',
            'price' => 1500.00,
        ],
        'express' => [
            'id' => 'express',
            'name' => 'Express delivery',
            'description' => 'Priority delivery in 1-2 business days',
            'price' => 3500.00,
        ],
        'free' => [
            'id' => 'free',
            'name' => 'Free delivery',
            'description' => 'Delivery in 5-7 business days',
            'price' => 0.00,
        ],
    ],

    'payment_methods' => [
        [
            'id' => 'paystack',
            'name' => 'Paystack',
            'description' => 'Pay securely with card, bank transfer, or USSD',
        ],
    ],

    'refund_window_hours' => (int) env('CHECKOUT_REFUND_WINDOW_HOURS', 24),
    'escrow_hold_hours' => (int) env('CHECKOUT_ESCROW_HOLD_HOURS', 48),
    'platform_fee_rate' => (float) env('CHECKOUT_PLATFORM_FEE_RATE', 0.10),
    'unpaid_order_expiry_minutes' => (int) env('CHECKOUT_UNPAID_ORDER_EXPIRY_MINUTES', 30),
    'auto_payouts' => (bool) env('PAYSTACK_AUTO_PAYOUTS', false),
];

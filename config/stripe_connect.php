<?php

return [
    'paused' => env('TIPS_PAUSED', true) !== false,
    'enabled' => (bool) env('STRIPE_TIPS_ENABLED', false),
    'secret' => env('STRIPE_CONNECT_SECRET'),
    'connected_webhook_secret' => env('STRIPE_CONNECT_WEBHOOK_SECRET'),
    'platform_webhook_secret' => env('STRIPE_CONNECT_PLATFORM_WEBHOOK_SECRET'),
    'livemode' => (bool) env('STRIPE_CONNECT_LIVEMODE', false),
    'live' => [
        'secret' => env('STRIPE_CONNECT_LIVE_SECRET'),
        'connected_webhook_secret' => env('STRIPE_CONNECT_LIVE_WEBHOOK_SECRET'),
        'platform_webhook_secret' => env('STRIPE_CONNECT_LIVE_PLATFORM_WEBHOOK_SECRET'),
    ],
    'commission_bps' => (int) env('STRIPE_TIP_COMMISSION_BPS', 1000),
    'estimated_fee_bps' => (int) env('STRIPE_TIP_ESTIMATED_FEE_BPS', 399),
    'estimated_fee_fixed_cents' => (int) env('STRIPE_TIP_ESTIMATED_FEE_FIXED_CENTS', 39),
];

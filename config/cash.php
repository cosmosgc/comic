<?php

return [
    'name' => trim((string) env('CASH_CURRENCY_NAME', 'Cash')) ?: 'Cash',
    'default_gateway' => env('CASH_DEFAULT_GATEWAY'),
    'provider_fees' => json_decode((string) env('CASH_PROVIDER_FEES', '{}'), true) ?? [],
    'stripe_sandbox' => [
        'account' => env('CASH_STRIPE_TEST_ACCOUNT'),
        'secret' => env('CASH_STRIPE_TEST_SECRET'),
        'webhook_secret' => env('CASH_STRIPE_TEST_WEBHOOK_SECRET'),
    ],
    'stripe_live' => [
        'enabled' => env('CASH_STRIPE_LIVE_ENABLED', false) === true,
        'account' => env('CASH_STRIPE_LIVE_ACCOUNT'),
        'secret' => env('CASH_STRIPE_LIVE_SECRET'),
        'webhook_secret' => env('CASH_STRIPE_LIVE_WEBHOOK_SECRET'),
    ],
];

<?php

return [
    'enabled' => (bool) env('PREMIUM_ENABLED', false),
    'stripe_secret' => env('STRIPE_SECRET'),
    'stripe_webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
    'currency' => env('PREMIUM_CURRENCY', 'BRL'),
    'amounts' => [
        'monthly' => env('PREMIUM_MONTHLY_AMOUNT'),
        'yearly' => env('PREMIUM_YEARLY_AMOUNT'),
    ],
    'donations_enabled' => (bool) env('PREMIUM_DONATIONS_ENABLED', false),
    'donation_goal_amount' => null,
    'gifts_enabled' => (bool) env('PREMIUM_GIFTS_ENABLED', false),
    'operating_cost_amount' => env('PREMIUM_OPERATING_COST_AMOUNT'),
    'donation_amounts' => [
        'small' => env('PREMIUM_DONATION_SMALL_AMOUNT', '5.00'),
        'medium' => env('PREMIUM_DONATION_MEDIUM_AMOUNT', '10.00'),
        'large' => env('PREMIUM_DONATION_LARGE_AMOUNT', '25.00'),
    ],
    'legacy_prices' => [
        'monthly' => env('STRIPE_PREMIUM_MONTHLY_PRICE'),
        'yearly' => env('STRIPE_PREMIUM_YEARLY_PRICE'),
    ],
    'profile_themes' => (bool) env('PREMIUM_PROFILE_THEMES', true),
    'forum_banners' => (bool) env('PREMIUM_FORUM_BANNERS', false),
    'early_access' => (bool) env('PREMIUM_EARLY_ACCESS', true),
    'themes' => [
        'classic' => ['label' => 'Clássico', 'banner' => 'from-indigo-900 via-zinc-900 to-zinc-900', 'border' => 'border-zinc-800', 'accent' => 'text-zinc-100'],
        'aurora' => ['label' => 'Aurora', 'banner' => 'from-teal-800 via-indigo-900 to-fuchsia-900', 'border' => 'border-teal-500', 'accent' => 'text-teal-300'],
        'sunset' => ['label' => 'Pôr do sol', 'banner' => 'from-orange-800 via-rose-900 to-violet-900', 'border' => 'border-rose-500', 'accent' => 'text-rose-300'],
    ],
    'frames' => [
        'none' => ['label' => 'Sem moldura', 'class' => 'border-zinc-900'],
        'gold' => ['label' => 'Dourada', 'class' => 'border-amber-400'],
        'violet' => ['label' => 'Violeta', 'class' => 'border-violet-400'],
    ],
    'accents' => [
        'default' => ['label' => 'Do tema', 'class' => ''],
        'mint' => ['label' => 'Menta', 'class' => 'text-teal-300'],
        'rose' => ['label' => 'Rosa', 'class' => 'text-rose-300'],
    ],
];

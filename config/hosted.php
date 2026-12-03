<?php

return [
    'enabled' => env('MIGRATOR_HOSTED', false),
    'stripe_key' => env('MIGRATOR_STRIPE_KEY'),
    'stripe_webhook_secret' => env('MIGRATOR_STRIPE_WEBHOOK_SECRET'),
    'stripe_live' => env('MIGRATOR_STRIPE_LIVE', false),
    'credit_price' => env('MIGRATOR_STRIPE_CREDIT_PRICE'),
    'credits_per_pack' => (int) env('MIGRATOR_CREDITS_PER_PACK', 1),
];

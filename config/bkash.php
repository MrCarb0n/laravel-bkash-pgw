<?php

return [

    'sandbox' => env('BKASH_SANDBOX', true),

    // Legacy version segment, still used by the payout (B2B/B2C) endpoint
    // families, which have no v2 successor in the current bKash docs.
    // Tokenized payments/agreements/auth use /v2/tokenized-checkout directly.
    'api_version' => 'v1.2.0-beta',

    'base_urls' => [
        'sandbox'    => env('BKASH_SANDBOX_BASE_URL', 'https://tokenized.sandbox.bka.sh'),
        'production' => env('BKASH_PRODUCTION_BASE_URL', 'https://tokenized.pay.bka.sh'),
    ],

    // Host family for the Checkout API (B2C payout); Tokenized uses base_urls above.
    'checkout_urls' => [
        'sandbox'    => env('BKASH_CHECKOUT_SANDBOX_BASE_URL', 'https://checkout.sandbox.bka.sh'),
        'production' => env('BKASH_CHECKOUT_PRODUCTION_BASE_URL', 'https://checkout.pay.bka.sh'),
    ],

    'callback_url' => env('BKASH_CALLBACK_URL'),

    // Expected SNS TopicArn for webhooks (e.g. arn:aws:sns:ap-southeast-1:<acct>:bpt_<msisdn>).
    // Notifications with any other TopicArn are rejected. Required in production.
    'webhook_topic_arn' => env('BKASH_WEBHOOK_TOPIC_ARN'),

    'accounts' => [
        'default' => [
            'app_key'    => env('BKASH_APP_KEY'),
            'app_secret' => env('BKASH_APP_SECRET'),
            'username'   => env('BKASH_USERNAME'),
            'password'   => env('BKASH_PASSWORD'),

            // Optional Checkout-API credentials for B2C payouts (separate issuer
            // from tokenized credentials). All four must be set to take effect;
            // otherwise B2C falls back to the main credentials above.
            'checkout_app_key'    => env('BKASH_CHECKOUT_APP_KEY'),
            'checkout_app_secret' => env('BKASH_CHECKOUT_APP_SECRET'),
            'checkout_username'   => env('BKASH_CHECKOUT_USERNAME'),
            'checkout_password'   => env('BKASH_CHECKOUT_PASSWORD'),
        ],
    ],

    'cache' => [
        'store'      => null,
        'ttl_buffer' => 300,
    ],

    'http' => [
        'timeout'         => 30,
        'connect_timeout' => 10,
        'retry'           => 2,
        'retry_delay'     => 100000, // microseconds between retries, scaled by attempt
    ],

];

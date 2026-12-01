<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'pixelforge' => [
        'base_url' => env('PIXELFORGE_BASE_URL', 'https://pixelforge.promptedit.dev/v1'),
        'api_key' => env('PIXELFORGE_API_KEY'),
        // Signing secret (whsec_...) of the API key above, used to verify webhooks.
        'webhook_secret' => env('PIXELFORGE_WEBHOOK_SECRET'),
        // Seconds to wait for a response.
        'timeout' => (int) env('PIXELFORGE_TIMEOUT', 15),
        // Total attempts for retryable failures (429/503/connection errors).
        'max_attempts' => (int) env('PIXELFORGE_MAX_ATTEMPTS', 3),
        // Never wait longer than this (seconds) between retries inside a request.
        'max_retry_delay' => (int) env('PIXELFORGE_MAX_RETRY_DELAY', 5),
        // Cache store (config/cache.php) and lifetime (seconds) for GET /v1/pricing.
        'cache_store' => env('PIXELFORGE_CACHE_STORE', 'pixelforge'),
        'pricing_ttl' => (int) env('PIXELFORGE_PRICING_TTL', 600),
        // Idempotency-Key = this prefix + the order id. Keys are scoped to the whole Pixelforge account and never
        // expire, so set a distinct prefix per environment (e.g. "prod-") if environments share an account.
        'idempotency_prefix' => (string) env('PIXELFORGE_IDEMPOTENCY_PREFIX', ''),
    ],

];

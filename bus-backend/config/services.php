<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'demo_requests' => [
        'recipient' => env('DEMO_REQUESTS_RECIPIENT'),
        'notifications_enabled' => filter_var(env('DEMO_REQUEST_NOTIFICATIONS_ENABLED', false), FILTER_VALIDATE_BOOL),
    ],

    'cloudflare_analytics' => [
        'account_id' => env('CLOUDFLARE_ACCOUNT_ID'),
        'api_token' => env('CLOUDFLARE_ANALYTICS_API_TOKEN'),
        'host' => env('CLOUDFLARE_ANALYTICS_HOST', 'transpory.online'),
        'cache_minutes' => (int) env('CLOUDFLARE_ANALYTICS_CACHE_MINUTES', 10),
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

    'firebase' => [
        'database_url' => env('FIREBASE_DATABASE_URL'),
        'credentials' => env('FIREBASE_CREDENTIALS'),
        'project_id' => env('GOOGLE_CLOUD_PROJECT', env('FIREBASE_PROJECT_ID', 'demo-bustracker')),
        'sync_driver' => env('FIREBASE_SYNC_DRIVER', 'kreait'),
        'database_emulator_host' => env('FIREBASE_DATABASE_EMULATOR_HOST'),
        'emulator_token' => env('FIREBASE_EMULATOR_TOKEN'),
    ],

    'stripe' => [
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
    ],

    'xai' => [
        'key' => env('XAI_API_KEY'),
        'base_url' => env('XAI_BASE_URL', 'https://api.x.ai/v1'),
        'model' => env('XAI_MODEL', 'grok-4.3'),
    ],

];

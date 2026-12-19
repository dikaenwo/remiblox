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

    'sumopod' => [
        'env' => env('SUMOPOD_ENV', 'production'),
        'api_key' => env('SUMOPOD_API_KEY', ''),
        'webhook_token' => env('SUMOPOD_WEBHOOK_TOKEN', ''),
        'webhook_secret' => env('SUMOPOD_WEBHOOK_SECRET', ''),
        'return_url' => env('SUMOPOD_RETURN_URL', 'https://remiblox.store/'),
    ],

    'robux_worker' => [
        'host' => env('ROBUX_WORKER_HOST', '127.0.0.1'),
        'port' => (int) env('ROBUX_WORKER_PORT', 3003),
        'secret' => env('ROBUX_WORKER_SECRET', ''),
        'callback_url' => env('ROBUX_WORKER_CALLBACK_URL', ''),
    ],

    'wa_bot' => [
        'enabled' => (bool) env('WA_BOT_ENABLED', false),
        'host' => env('WA_BOT_HOST', '127.0.0.1'),
        'port' => (int) env('WA_BOT_PORT', 3004),
        'secret' => env('WA_BOT_SECRET', ''),
    ],

];

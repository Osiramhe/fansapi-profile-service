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

    'onlyfans' => [
        'driver' => env('UPSTREAM_DRIVER', 'simulator'),
        'base_url' => env('UPSTREAM_BASE_URL'),
        'profile_path' => env('UPSTREAM_PROFILE_PATH', '/users/{username}'),
        'timeout' => (int) env('UPSTREAM_TIMEOUT', 12),
        'connect_timeout' => (int) env('UPSTREAM_CONNECT_TIMEOUT', 5),
        'token' => env('UPSTREAM_TOKEN'),
    ],

];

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

    'brevo' => [
        'key' => env('BREVO_API_KEY'),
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

    'paymongo' => [
        // Master switch for online payment (App\Support\OnlinePayments). Off:
        // cash / pay-at-resort only, and no request ever reaches PayMongo.
        'enabled' => (bool) env('PAYMENTS_ONLINE_ENABLED', true),
        'secret_key' => env('PAYMONGO_SECRET_KEY'),
        'public_key' => env('PAYMONGO_PUBLIC_KEY'),
        'webhook_secret' => env('PAYMONGO_WEBHOOK_SECRET'),
        'base_url' => env('PAYMONGO_BASE_URL', 'https://api.paymongo.com/v1'),
        // What PayMongo's checkout page offers for an online payment (2026-11-18):
        // GCash and QR Ph (scan with GCash, Maya or most bank apps). Set
        // PAYMONGO_ONLINE_METHODS=gcash if the account has no QR Ph.
        'online_methods' => array_values(array_filter(array_map('trim', explode(',', (string) env('PAYMONGO_ONLINE_METHODS', 'gcash,qrph'))))),
    ],

];

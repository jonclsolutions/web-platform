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
        'token' => env('POSTMARK_TOKEN'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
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

    'turnstile' => [
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
        'verify_url' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
        // Domains a token may come from (CaptchaVerificationService checks `hostname` of the answer):
        // TURNSTILE_HOSTNAMES (comma separated), else the domain of APP_URL in production, else none
        // (local development and tests - the test keys of Cloudflare answer another hostname). An
        // EMPTY TURNSTILE_HOSTNAMES counts as not set (`?:`) - an empty line in .env must never
        // switch the check off.
        'hostnames'  => array_values(array_filter(array_map('trim', explode(',', (string) (env('TURNSTILE_HOSTNAMES') ?: (
            env('APP_ENV') === 'production' ? (string) parse_url((string) env('APP_URL', ''), PHP_URL_HOST) : ''
        )))))),
    ],

];

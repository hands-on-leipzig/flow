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

    'draht_api' => [
        'base_url' => env('DRAHT_API_URL'),
        'key' => env('DRAHT_API_KEY'),
    ],

    'gotenberg' => [
        'url' => env('GOTENBERG_URL'),
        'username' => env('GOTENBERG_USERNAME'),
        'password' => env('GOTENBERG_PASSWORD'),
        'print_page_base_url' => env('PRINT_PAGE_BASE_URL'),
        'timeout' => (int) env('GOTENBERG_TIMEOUT', 90),
    ],
    'nominatim' => [
        'url' => env('NOMINATIM_URL', 'https://nominatim.openstreetmap.org/search'),
        'min_interval' => (float) env('NOMINATIM_MIN_INTERVAL', 1.1),
        // Comma separated ISO codes, empty for a worldwide search.
        'countrycodes' => env('NOMINATIM_COUNTRYCODES', 'de'),
        'timeout' => (int) env('NOMINATIM_TIMEOUT', 8),
    ],

    // Pages that may call /geocode and /geocode-cities: these domains and their subdomains.
    'own_apps' => [
        'domains' => array_filter(array_map('trim', explode(',', (string) env('OWN_APP_DOMAINS', 'hands-on-technology.org,handson.tools')))),
    ],

    'keycloak' => [
        'public_key_path' => env('KEYCLOAK_PUBLIC_KEY_PATH'),
    ],

    'github' => [
        'token' => env('GITHUB_TOKEN'),
    ],


];

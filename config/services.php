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

    // Read through config(), never env(), outside this file: env() is empty once config is cached.
    'google_maps' => [
        'server_key' => env('GOOGLE_MAPS_SERVER_KEY') ?: env('GOOGLE_MAPS_API_KEY'),
        // The browser key is public (it's in every page), so it never falls back to another key.
        'browser_key' => env('GOOGLE_MAPS_BROWSER_KEY'),
        'map_id' => env('GOOGLE_MAPS_MAP_ID') ?: 'DEMO_MAP_ID',
    ],

    // Open-Meteo's paid plan (OpenMeteoBudget). Empty: the free, non-commercial one. Server only, never in a page.
    'open_meteo' => [
        'key' => env('OPEN_METEO_KEY'),
    ],

    'ctms' => [
        'client_ip_header' => env('CLIENT_IP_HEADER'),
        'og_font_path' => env('OG_FONT_PATH'),
        // Where the weekly pass check (ctms:check-passes) emails changes.
        'admin_email' => env('CTMS_ADMIN_EMAIL'),
    ],

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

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

];

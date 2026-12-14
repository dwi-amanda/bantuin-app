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
    'ml' => [
        'base_url' => env('ML_SERVICE_URL', 'http://localhost:8001'),
        'timeout' => env('ML_SERVICE_TIMEOUT', 2), // detik, selaras dengan NFR-11
    ],
    'midtrans' => [
        'server_key' => env('MIDTRANS_SERVER_KEY'),
        'client_key' => env('MIDTRANS_CLIENT_KEY'),

        // PENTING (per 28 Oktober 2026): Midtrans memisahkan kunci verifikasi
        // signature dari Server Key. JANGAN pakai server_key untuk verifikasi
        // webhook -- ambil "Signature Secret Key" terpisah dari dashboard
        // Midtrans (Settings > Access Keys > Signature Secret Key). Banyak
        // tutorial lama masih memakai server_key untuk ini -- itu SUDAH TIDAK
        // BERLAKU per tanggal di atas.
        'signature_secret_key' => env('MIDTRANS_SIGNATURE_SECRET_KEY'),

        'is_production' => env('MIDTRANS_IS_PRODUCTION', false),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
    ],
    'brevo' => [
        'key' => env('BREVO_API_KEY'),
    ],

];

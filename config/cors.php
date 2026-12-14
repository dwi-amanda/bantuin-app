<?php

return [
    // Path yang boleh diakses lintas-origin (FE di port berbeda dari BE)
    'paths' => ['api/*', 'broadcasting/auth', 'storage/*'],

    'allowed_methods' => ['*'],

    // Daftar origin FE, dipisah koma di .env
    'allowed_origins' => array_filter(array_map(
        'trim',
        explode(',', env('CORS_ALLOWED_ORIGINS', 'http://localhost:5173,http://127.0.0.1:5173, https://bantuin-react-production-e53325e7.up.railway.app'))
    )),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    // Autentikasi memakai Bearer token (bukan cookie), jadi false.
    'supports_credentials' => false,
];

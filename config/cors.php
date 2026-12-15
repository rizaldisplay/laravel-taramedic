<?php

/*
 * CORS untuk frontend Next.js. supports_credentials = true agar cookie HttpOnly perangkat publik
 * (Mesin Antrean / Layar Antrean) ikut terkirim. Batasi CORS_ALLOWED_ORIGINS ke domain frontend
 * di produksi (dipisah koma); "*" hanya untuk pengembangan.
 */
return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', '*'))))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,
];

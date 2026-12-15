<?php

return [
    // true = Mesin Antrean & Layar Antrean wajib terhubung (cookie perangkat aktif) untuk memakai
    // endpoint publik antrean. Default false agar perangkat lama tetap jalan selama masa transisi.
    'wajib' => (bool) env('PUBLIC_DEVICE_ENFORCE', false),

    // Masa berlaku kode pairing dari admin (menit) dan permintaan QR dari perangkat (menit).
    'kode_ttl' => (int) env('PUBLIC_DEVICE_CODE_TTL', 60),
    'permintaan_ttl' => 10,

    'cookie_token' => 'taramedic_perangkat',
    'token_hari' => 365,
];

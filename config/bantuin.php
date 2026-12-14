<?php

return [
    // Tiga kampus UNESA. Hanya label pilihan; tidak ada koordinat kampus.
    // Koordinat hanya dimiliki titik penjemputan dan titik tujuan tiap tugas.
    'campuses' => [
        'ketintang' => 'Ketintang',
        'lidah_wetan' => 'Lidah Wetan',
        'magetan' => 'Magetan',
    ],

    // Pembayaran cash tidak dilindungi escrow, jadi dibatasi.
    'cash' => [
        'enabled' => (bool) env('BANTUIN_CASH_ENABLED', true),
        'max_price' => (int) env('BANTUIN_CASH_MAX_PRICE', 100000),
        'min_requester_trust_score' => (float) env('BANTUIN_CASH_MIN_TRUST', 40),
    ],

    // Tugas berstatus "claimed" (Midtrans) yang belum dibayar selama ini
    // otomatis dilepas dan kembali ke daftar. Juga jadi masa berlaku Snap token.
    'unpaid_claim_timeout_minutes' => (int) env('BANTUIN_UNPAID_CLAIM_TIMEOUT', 30),

    // Dipakai hanya bila ML Service tidak bisa dihubungi.
    // Samakan dengan taxonomy di ML Service (GET /categories).
    'fallback_categories' => [
        'jastip_makanan',
        'antar_barang',
        'print_fotokopi',
        'jasa_kampus',
        'lainnya',
    ],
];
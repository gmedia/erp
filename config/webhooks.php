<?php

return [
    // Nama antrean pengiriman webhook (job tidak pernah mengirim HTTP di request web / transaksi DB).
    'queue' => env('WEBHOOK_QUEUE', 'default'),

    // `http` (port 80) hanya diizinkan untuk lingkungan lokal/dev. Produksi: https saja (port 443).
    'allow_insecure_http' => (bool) env('WEBHOOK_ALLOW_INSECURE_HTTP', false),

    // Batas waktu satu percobaan kirim; dikunci 1..10 detik.
    'timeout_seconds' => min(10, max(1, (int) env('WEBHOOK_TIMEOUT_SECONDS', 10))),

    // Percobaan ke-N yang gagal -> jadwal ulang sesuai backoff; percobaan ke-5 gagal -> dead_letter.
    'max_attempts' => 5,
    'backoff_seconds' => [60, 300, 900, 3600, 14400],

    // Kegagalan beruntun sebelum endpoint dinonaktifkan otomatis.
    'circuit_breaker_threshold' => 20,

    // Lama secret lama tetap ikut menandatangani setelah rotasi (jam).
    'rotation_grace_hours' => (int) env('WEBHOOK_ROTATION_GRACE_HOURS', 24),
];

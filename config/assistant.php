<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Store cache untuk lock giliran Asisten (F0b-3, temuan B2)
    |--------------------------------------------------------------------------
    |
    | Kosong = ikuti cache store default aplikasi (CACHE_STORE). Default
    | .env.example adalah "database", sehingga tidak ada hardcode store.
    | Set ke "redis" hanya bila Valkey/Redis dikonfigurasi di cache.stores.
    |
    */
    'lock_store' => env('ASSISTANT_LOCK_STORE', ''),

    /*
    |--------------------------------------------------------------------------
    | Retensi percakapan (assistant:prune, temuan B11)
    |--------------------------------------------------------------------------
    */
    'retention_days' => (int) env('ASSISTANT_RETENTION_DAYS', 90),

];

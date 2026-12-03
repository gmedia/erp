<?php

// Kunci URL publik ULID (#817/#818). Transisi: route binding menerima id numerik
// selama `numeric_route_fallback` aktif. Setelah rilis APK ber-ulid dan banner
// pembaruan (keputusan #817), fallback dimatikan dengan
// ULID_NUMERIC_ROUTE_FALLBACK=false.
return [

    /*
    |--------------------------------------------------------------------------
    | Fallback id numerik di route binding
    |--------------------------------------------------------------------------
    |
    | true  : URL berisi id numerik masih diterima dan dicatat ke log.
    | false : id numerik ditolak (404), hanya ULID yang diterima.
    |
    */

    'numeric_route_fallback' => (bool) env('ULID_NUMERIC_ROUTE_FALLBACK', true),

    /*
    |--------------------------------------------------------------------------
    | Channel log untuk pemakaian fallback numerik
    |--------------------------------------------------------------------------
    |
    | Gunakan channel terpisah bila ingin memantau transisi tanpa mengotori log
    | utama. Default `stack` mengikuti LOG_STACK.
    |
    */

    'log_channel' => env('ULID_LOG_CHANNEL', 'stack'),

];

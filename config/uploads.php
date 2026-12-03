<?php

// Konfigurasi chunk upload (#813). Setiap purpose mendefinisikan ekstensi, MIME hasil
// deteksi isi berkas (finfo), ukuran maksimum, dan folder permanen tujuan. Purpose
// modul nyata ditambahkan di issue migrasi masing-masing (U1–U5).
return [

    /*
    |--------------------------------------------------------------------------
    | Disk
    |--------------------------------------------------------------------------
    |
    | Disk object storage aplikasi. Berkas hasil gabungan disimpan di
    | `tmp/uploads/{ulid}` lalu dipindah ke folder permanen saat dipakai.
    |
    */

    'disk' => env('UPLOADS_DISK', env('FILESYSTEM_DISK', 'local')),

    /*
    |--------------------------------------------------------------------------
    | Potongan sementara
    |--------------------------------------------------------------------------
    |
    | Potongan disimpan di disk lokal sementara sebelum digabung. Penggabungan
    | dilakukan secara streaming, tidak pernah memuat seluruh berkas ke memori.
    |
    */

    'chunks_disk' => env('UPLOADS_CHUNKS_DISK', 'local'),

    'chunk_directory' => 'chunks',

    'temp_directory' => 'tmp/uploads',

    'chunk_size' => 1024 * 1024,

    /*
    |--------------------------------------------------------------------------
    | Masa berlaku & pembersihan
    |--------------------------------------------------------------------------
    */

    'expires_after_hours' => 24,

    /*
    |--------------------------------------------------------------------------
    | Purpose
    |--------------------------------------------------------------------------
    |
    | `folder` = folder permanen pada disk yang sama (dengan nama berkas acak).
    | `extensions` dan `mimes` adalah whitelist; MIME dibaca dari isi berkas.
    | `max_kb` adalah ukuran maksimum dalam kilobyte.
    |
    */

    'purposes' => [
        'test' => [
            'folder' => 'test-uploads',
            'extensions' => ['txt', 'jpg', 'png'],
            'mimes' => ['text/plain', 'image/jpeg', 'image/png'],
            'max_kb' => 1024,
        ],
    ],

];

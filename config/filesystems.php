<?php

// Disk object storage utama aplikasi (FILESYSTEM_DISK, biasanya "s3").
// Arsip backup memakai konfigurasi yang sama supaya container scheduler (penulis)
// dan web (pembaca daftar/unduhan) menunjuk bucket yang sama tanpa volume bersama.
$primaryDisk = env('FILESYSTEM_DISK', 'local');

// Dua kelas bucket object storage (T5D-PR3, #1200):
//  - privat (`s3`, ekspor, backup, lampiran): AWS_PRIVATE_BUCKET, fallback ke AWS_BUCKET
//    sehingga instalasi lama yang hanya menyetel AWS_BUCKET tetap berjalan tanpa perubahan.
//  - publik (`public_assets`): khusus aset branding publik, AWS_PUBLIC_BUCKET.
$objectStorage = [
    'driver' => 's3',
    'key' => env('AWS_ACCESS_KEY_ID'),
    'secret' => env('AWS_SECRET_ACCESS_KEY'),
    'region' => env('AWS_DEFAULT_REGION'),
    'bucket' => env('AWS_PRIVATE_BUCKET', env('AWS_BUCKET')),
    'url' => env('AWS_URL'),
    'endpoint' => env('AWS_ENDPOINT'),
    'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
    'visibility' => 'private',
    'throw' => false,
    'report' => false,
];

$publicObjectStorage = [
    'driver' => 's3',
    'key' => env('AWS_ACCESS_KEY_ID'),
    'secret' => env('AWS_SECRET_ACCESS_KEY'),
    'region' => env('AWS_DEFAULT_REGION'),
    'bucket' => env('AWS_PUBLIC_BUCKET', env('AWS_BUCKET', 'local-public')),
    'url' => env('AWS_PUBLIC_URL', env('AWS_URL')),
    'endpoint' => env('AWS_ENDPOINT'),
    'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
    'visibility' => 'public',
    'throw' => false,
    'report' => false,
];

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => $primaryDisk,

    /*
    |--------------------------------------------------------------------------
    | Generated File Disk
    |--------------------------------------------------------------------------
    |
    | Excel exports and asset-movement documents are written here. Production
    | runs several replicas with no shared volume, so a container-local disk
    | loses the file on the next deploy and 404s when a request lands on a
    | different replica. Set EXPORT_DISK=s3 there. The default stays "public"
    | so local and test setups keep working unchanged. When set to "s3" the
    | files live in the private bucket (visibility "private", signed URLs).
    |
    */

    'export_disk' => env('EXPORT_DISK', 'public'),

    /*
    |--------------------------------------------------------------------------
    | Branding Asset Disk
    |--------------------------------------------------------------------------
    |
    | Disk untuk aset branding publik (logo, favicon). Kosong = otomatis:
    | `public_assets` saat UPLOADS_DISK=s3, selain itu mengikuti disk unggahan.
    |
    */

    'branding_disk' => env('BRANDING_DISK'),

    'export_url_ttl_minutes' => (int) env('EXPORT_URL_TTL_MINUTES', 30),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_ENDPOINT', env('APP_URL')) . '/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        // Tujuan arsip backup. Saat disk utama adalah object storage, arsip memakai
        // bucket yang sama (bukan bucket terpisah) agar scheduler dan web membaca
        // tujuan yang sama. Lingkungan lokal/test tetap memakai disk lokal.
        'backups' => $primaryDisk === 's3'
            ? $objectStorage
            : [
                'driver' => 'local',
                'root' => env('BACKUP_LOCAL_ROOT', storage_path('app/backups')),
                'throw' => false,
                'report' => false,
            ],

        's3' => $objectStorage,

        // Aset branding publik (logo). Bucket terpisah dari `s3` bila AWS_PUBLIC_BUCKET disetel.
        'public_assets' => $publicObjectStorage,

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];

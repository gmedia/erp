<?php

use App\Models\VehicleLoan;

return [
    /*
    |--------------------------------------------------------------------------
    | Vehicle Loan — public base URL
    |--------------------------------------------------------------------------
    |
    | Deep links in email notifications and printed QR codes are generated from
    | the existing frontend URL setting. No production URL is hardcoded here.
    |
    */

    'public_base_url' => config('app.frontend_url', config('app.url')),

    /*
    |--------------------------------------------------------------------------
    | QR paths (appended to public_base_url)
    |--------------------------------------------------------------------------
    */

    'qr_paths' => [
        'request' => '/vehicle-loans/request',
        'pickup' => '/vehicle-loans/pickup',
        'return' => '/vehicle-loans/return',
        'security' => '/vehicle-loans/security',
    ],

    /*
    |--------------------------------------------------------------------------
    | Deep link (aplikasi Android / Capacitor)
    |--------------------------------------------------------------------------
    |
    | Scheme deep link = env build CAPACITOR_APP_ID, sama dengan applicationId
    | build APK (capacitor.config.ts, android/app/build.gradle). Bila env itu
    | kosong, nilainya null (belum dikonfigurasi) sehingga halaman QR dan profil
    | aset tidak mencetak deep link ke aplikasi yang tidak ada.
    |
    */

    'deep_link_scheme' => trim((string) env('CAPACITOR_APP_ID')) ?: null,

    'deep_link_paths' => [
        'request' => '/vehicle-loans/request',
        'pickup' => '/vehicle-loans/pickup',
        'return' => '/vehicle-loans/return',
        'security' => '/vehicle-loans/security',
    ],

    /*
    |--------------------------------------------------------------------------
    | Approval flow
    |--------------------------------------------------------------------------
    |
    | TriggerApprovalAction::resolveFlow() matches approvable_type against
    | $entity->getMorphClass(). Without a morph map this is the FQCN.
    |
    */

    'approval_flow_code' => env('VEHICLE_LOAN_APPROVAL_FLOW_CODE', 'vehicle_loan_default'),
    'approvable_type' => VehicleLoan::class,

    /*
    |--------------------------------------------------------------------------
    | Vehicle asset categories
    |--------------------------------------------------------------------------
    |
    | Comma-separated asset category IDs, configured per tenant by an admin.
    | Never assume a fixed ID such as 1.
    |
    */

    'vehicle_asset_category_ids' => array_values(array_filter(
        array_map('intval', explode(',', (string) env('VEHICLE_ASSET_CATEGORY_IDS', ''))),
    )),

    /*
    |--------------------------------------------------------------------------
    | Photo uploads
    |--------------------------------------------------------------------------
    |
    | SIM/selfie photos are sensitive: keep them on a private disk and serve
    | them through a signed, authorized controller. Do NOT use the 'public'
    | disk (it is world-readable via the /storage symlink).
    |
    */

    'photo_disk' => env('VEHICLE_LOAN_PHOTO_DISK', 'local'),
    // Satu sumber batas foto (#826). config/uploads.php memakai env yang sama
    // untuk purpose vehicle_loan_*; ubah di sini hanya lewat env VEHICLE_LOAN_PHOTO_MAX_MB.
    'photo_max_mb' => (int) env('VEHICLE_LOAN_PHOTO_MAX_MB', 20),
    'photo_retention_days' => (int) env('VEHICLE_LOAN_PHOTO_RETENTION_DAYS', 365),
    'draft_expiry_days' => (int) env('VEHICLE_LOAN_DRAFT_EXPIRY_DAYS', 7),

    /*
    |--------------------------------------------------------------------------
    | Permission names (managed by MenuSeeder / permission UI)
    |--------------------------------------------------------------------------
    */

    'permissions' => [
        'view' => 'vehicle_loan',
        'request' => 'vehicle_loan.request',
        'pickup' => 'vehicle_loan.pickup',
        'return' => 'vehicle_loan.return',
        'security' => 'vehicle_loan.security',
        'report' => 'vehicle_loan.report',
        'master' => 'vehicle_loan.master',
    ],
];

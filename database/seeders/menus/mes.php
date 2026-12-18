<?php

/**
 * Menu Shop-Floor Tablet MES (T9B-PR8, #1688).
 * Dimuat otomatis oleh MenuSeeder melalui `LoadsModularDefinitions`; izin dibuat oleh
 * `database/seeders/permissions/mes.php` dan migrasi
 * `2027_05_12_000350_add_mes_permissions`. Ikon `MonitorSmartphone` sudah terdaftar
 * di `resources/js/lib/icon-map.ts`.
 */
return [
    [
        'name' => 'mes',
        'display_name' => 'Shop-Floor MES',
        'permissions' => [
            'mes',
            'mes.operate',
            'mes.complete',
            'mes.manage',
        ],
        'icon' => 'MonitorSmartphone',
        'url' => 'mes',
        'child' => [],
    ],
];

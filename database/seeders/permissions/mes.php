<?php

/**
 * Izin modul Shop-Floor Tablet MES (T9B-PR7, #1684).
 * Dimuat otomatis oleh PermissionSeeder melalui `LoadsModularDefinitions`; migrasi
 * `add_mes_permissions` melakukan `updateOrCreate` yang sama agar instalasi lama
 * tanpa seeder tetap memiliki izin ini.
 */
return [
    [
        'name' => 'mes',
        'display_name' => 'Shop-Floor Tablet MES',
        'child' => [
            ['name' => 'mes.operate', 'display_name' => 'Operate Shop-Floor Tablet MES', 'child' => []],
            ['name' => 'mes.complete', 'display_name' => 'Complete Shop-Floor Production Orders', 'child' => []],
            ['name' => 'mes.manage', 'display_name' => 'Manage Shop-Floor Tablet MES', 'child' => []],
        ],
    ],
];

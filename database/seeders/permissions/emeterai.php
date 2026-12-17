<?php

/**
 * Izin modul e-Meterai (T7B2-PR4, #1623).
 * Dimuat otomatis oleh PermissionSeeder melalui `LoadsModularDefinitions`; migrasi
 * `create_emeterai_tables_and_permissions` melakukan `updateOrCreate` yang sama agar
 * instalasi lama tanpa seeder tetap memiliki izin ini.
 */
return [
    [
        'name' => 'emeterai',
        'display_name' => 'e-Meterai Management',
        'child' => [
            ['name' => 'emeterai.manage', 'display_name' => 'Manage e-Meterai', 'child' => []],
            ['name' => 'emeterai.stamp', 'display_name' => 'Stamp Document with e-Meterai', 'child' => []],
            ['name' => 'emeterai.void', 'display_name' => 'Void e-Meterai Stamp', 'child' => []],
        ],
    ],
];

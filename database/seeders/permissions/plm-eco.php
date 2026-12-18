<?php

/**
 * Izin modul Engineering Change Orders (PLM / T9B-PR5, #1677).
 * Dimuat otomatis oleh PermissionSeeder melalui `LoadsModularDefinitions`; migrasi
 * `add_plm_eco_permissions` melakukan `updateOrCreate` yang sama agar instalasi lama
 * tanpa seeder tetap memiliki izin ini.
 */
return [
    [
        'name' => 'plm_eco',
        'display_name' => 'Engineering Change Orders',
        'child' => [
            ['name' => 'plm_eco.create', 'display_name' => 'Create Engineering Change Order', 'child' => []],
            ['name' => 'plm_eco.edit', 'display_name' => 'Edit Engineering Change Order', 'child' => []],
            ['name' => 'plm_eco.approve', 'display_name' => 'Approve Engineering Change Order', 'child' => []],
            ['name' => 'plm_eco.apply', 'display_name' => 'Apply Engineering Change Order', 'child' => []],
            ['name' => 'plm_eco.delete', 'display_name' => 'Delete Engineering Change Order', 'child' => []],
        ],
    ],
];

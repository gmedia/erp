<?php

/**
 * Izin modul Finite Capacity Scheduling / CRP (T9B-PR1, #1676).
 * Dimuat otomatis oleh PermissionSeeder melalui `LoadsModularDefinitions`; migrasi
 * `add_finite_crp_permissions` melakukan `updateOrCreate` yang sama agar instalasi
 * lama tanpa seeder tetap memiliki izin ini.
 */
return [
    [
        'name' => 'finite_crp',
        'display_name' => 'Finite Capacity Scheduling',
        'child' => [
            ['name' => 'finite_crp.create', 'display_name' => 'Create Finite CRP Run', 'child' => []],
            ['name' => 'finite_crp.apply', 'display_name' => 'Apply Finite CRP Run', 'child' => []],
            ['name' => 'finite_crp.delete', 'display_name' => 'Delete Finite CRP Run', 'child' => []],
        ],
    ],
];

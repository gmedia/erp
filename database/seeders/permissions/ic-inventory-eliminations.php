<?php

/**
 * Izin modul eliminasi laba persediaan antar perusahaan (T9A-PR4, #1681).
 * Dimuat otomatis oleh PermissionSeeder melalui `LoadsModularDefinitions`; migrasi
 * `add_ic_inventory_eliminations_permissions` melakukan `updateOrCreate` yang sama
 * agar instalasi lama tanpa seeder tetap memiliki izin ini.
 */
return [
    [
        'name' => 'ic_inventory_elimination',
        'display_name' => 'Intercompany Inventory Elimination',
        'child' => [
            ['name' => 'ic_inventory_elimination.create', 'display_name' => 'Create Intercompany Inventory Elimination', 'child' => []],
            ['name' => 'ic_inventory_elimination.edit', 'display_name' => 'Edit Intercompany Inventory Elimination', 'child' => []],
            ['name' => 'ic_inventory_elimination.delete', 'display_name' => 'Delete Intercompany Inventory Elimination', 'child' => []],
        ],
    ],
];

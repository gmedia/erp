<?php

/**
 * Izin migrasi data / cutover (T7A-PR1, #1577).
 * Dimuat otomatis oleh PermissionSeeder melalui `LoadsModularDefinitions`; migrasi data-migration
 * juga melakukan `updateOrCreate` yang sama agar instalasi lama tanpa seeder tetap memiliki izin ini.
 */
return [
    [
        'name' => 'data_migration',
        'display_name' => 'Migrasi Data',
        'child' => [
            ['name' => 'data_migration.create', 'display_name' => 'Buat Batch Migrasi Data', 'child' => []],
            ['name' => 'data_migration.commit', 'display_name' => 'Commit Batch Migrasi Data', 'child' => []],
            ['name' => 'data_migration.rollback', 'display_name' => 'Rollback Batch Migrasi Data', 'child' => []],
        ],
    ],
];

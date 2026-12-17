<?php

/**
 * Izin modul Kontrabon / Tukar Faktur (T7B1-PR3, #1582).
 * Dimuat otomatis oleh PermissionSeeder melalui `LoadsModularDefinitions`; migrasi
 * `add_kontrabon_permissions` melakukan `updateOrCreate` yang sama agar instalasi lama
 * tanpa seeder tetap memiliki izin ini.
 */
return [
    [
        'name' => 'kontrabon',
        'display_name' => 'Kontrabon',
        'child' => [
            ['name' => 'kontrabon.create', 'display_name' => 'Create Kontrabon', 'child' => []],
            ['name' => 'kontrabon.edit', 'display_name' => 'Edit Kontrabon', 'child' => []],
            ['name' => 'kontrabon.delete', 'display_name' => 'Delete Kontrabon', 'child' => []],
            ['name' => 'kontrabon.acknowledge', 'display_name' => 'Acknowledge Kontrabon', 'child' => []],
        ],
    ],
];

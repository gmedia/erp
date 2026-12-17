<?php

/**
 * Izin modul Visual BPA Rules (T8B-BPA1, #1636).
 * Dimuat otomatis oleh PermissionSeeder melalui `LoadsModularDefinitions`; migrasi
 * `create_bpa_rules_tables` melakukan `updateOrCreate` yang sama agar instalasi lama
 * tanpa seeder tetap memiliki izin ini.
 */
return [
    [
        'name' => 'bpa_rule',
        'display_name' => 'BPA Rule',
        'child' => [
            ['name' => 'bpa_rule.create', 'display_name' => 'Create BPA Rule', 'child' => []],
            ['name' => 'bpa_rule.edit', 'display_name' => 'Edit BPA Rule', 'child' => []],
            ['name' => 'bpa_rule.delete', 'display_name' => 'Delete BPA Rule', 'child' => []],
        ],
    ],
];

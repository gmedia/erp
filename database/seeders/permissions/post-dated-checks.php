<?php

/**
 * Izin modul Giro Mundur / Post-Dated Check (T7B1-PR4, #1585).
 * Dimuat otomatis oleh PermissionSeeder melalui `LoadsModularDefinitions`; migrasi
 * `add_post_dated_check_permissions` melakukan `updateOrCreate` yang sama agar instalasi lama
 * tanpa seeder tetap memiliki izin ini.
 */
return [
    [
        'name' => 'post_dated_check',
        'display_name' => 'Post-Dated Check',
        'child' => [
            ['name' => 'post_dated_check.create', 'display_name' => 'Create Post-Dated Check', 'child' => []],
            ['name' => 'post_dated_check.edit', 'display_name' => 'Edit Post-Dated Check', 'child' => []],
        ],
    ],
];

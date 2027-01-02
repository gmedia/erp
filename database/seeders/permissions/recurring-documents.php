<?php

/**
 * Izin Recurring Documents (#2353). Dimuat otomatis oleh PermissionSeeder melalui
 * `LoadsModularDefinitions`; migrasi `add_recurring_document_permissions` membuat baris yang sama
 * agar instalasi lama tanpa seeder tetap memiliki izin ini.
 */
return [
    [
        'name' => 'recurring_document',
        'display_name' => 'Recurring Documents',
        'child' => [
            ['name' => 'recurring_document.create', 'display_name' => 'Create Recurring Document', 'child' => []],
            ['name' => 'recurring_document.edit', 'display_name' => 'Edit Recurring Document', 'child' => []],
            ['name' => 'recurring_document.delete', 'display_name' => 'Delete Recurring Document', 'child' => []],
            ['name' => 'recurring_document.run', 'display_name' => 'Run Recurring Document', 'child' => []],
        ],
    ],
];

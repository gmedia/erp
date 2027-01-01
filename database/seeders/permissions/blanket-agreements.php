<?php

/**
 * Izin Blanket Purchase Agreements (#2304). Dimuat otomatis oleh PermissionSeeder melalui
 * `LoadsModularDefinitions`; migrasi `add_blanket_agreement_permissions` membuat baris yang sama
 * agar instalasi lama tanpa seeder tetap memiliki izin ini.
 */
return [
    [
        'name' => 'blanket_agreement',
        'display_name' => 'Blanket Purchase Agreement',
        'child' => [
            ['name' => 'blanket_agreement.create', 'display_name' => 'Create Blanket Purchase Agreement', 'child' => []],
            ['name' => 'blanket_agreement.edit', 'display_name' => 'Edit Blanket Purchase Agreement', 'child' => []],
            ['name' => 'blanket_agreement.delete', 'display_name' => 'Delete Blanket Purchase Agreement', 'child' => []],
            ['name' => 'blanket_agreement.activate', 'display_name' => 'Activate Blanket Purchase Agreement', 'child' => []],
            ['name' => 'blanket_agreement.release', 'display_name' => 'Release Blanket Purchase Agreement', 'child' => []],
            ['name' => 'blanket_agreement.close', 'display_name' => 'Close Blanket Purchase Agreement', 'child' => []],
        ],
    ],
];

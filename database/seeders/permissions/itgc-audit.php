<?php

/**
 * Izin modul paket bukti audit ITGC (T9C-PR5, #1686).
 * Dimuat otomatis oleh PermissionSeeder melalui `LoadsModularDefinitions`; migrasi
 * `add_itgc_audit_permissions` melakukan `updateOrCreate` yang sama agar instalasi
 * lama tanpa seeder tetap memiliki izin ini.
 */
return [
    [
        'name' => 'itgc_audit',
        'display_name' => 'ITGC Audit Evidence Package',
        'child' => [
            ['name' => 'itgc_audit.generate', 'display_name' => 'Generate ITGC Audit Evidence Package', 'child' => []],
            ['name' => 'itgc_audit.export', 'display_name' => 'Export ITGC Audit Evidence Package', 'child' => []],
            ['name' => 'itgc_audit.delete', 'display_name' => 'Delete ITGC Audit Evidence Package', 'child' => []],
        ],
    ],
];

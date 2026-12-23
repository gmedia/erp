<?php

/**
 * Izin modul Akuntansi Sewa PSAK 116 (T9A-PR6, #1675).
 * Dimuat otomatis oleh PermissionSeeder melalui `LoadsModularDefinitions`; migrasi
 * `add_leases_permissions` melakukan `updateOrCreate` untuk izin yang sama agar instalasi lama
 * tanpa seeder tetap memiliki izin ini. Migrasi itu masih memuat label lama (PSAK 73); label
 * terbaru diterapkan saat PermissionSeeder dijalankan (#2027).
 */
return [
    [
        'name' => 'lease',
        'display_name' => 'Lease Accounting (PSAK 116)',
        'child' => [
            ['name' => 'lease.create', 'display_name' => 'Create Lease Contract', 'child' => []],
            ['name' => 'lease.edit', 'display_name' => 'Edit Lease Contract', 'child' => []],
            ['name' => 'lease.delete', 'display_name' => 'Delete Lease Contract', 'child' => []],
            ['name' => 'lease.post', 'display_name' => 'Post Lease Contract', 'child' => []],
            ['name' => 'lease.remeasure', 'display_name' => 'Remeasure Lease Contract', 'child' => []],
        ],
    ],
];

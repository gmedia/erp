<?php

/**
 * Menu Akuntansi Sewa PSAK 116 / IFRS 16 (T9A-PR8, #1695).
 * Dimuat otomatis oleh MenuSeeder melalui `LoadsModularDefinitions`; izin `lease*`
 * sudah dibuat oleh `database/seeders/permissions/leases.php` dan migrasi #1675.
 */
return [
    [
        'name' => 'leases',
        'display_name' => 'PSAK 116 Leases',
        'permissions' => ['lease', 'lease.create', 'lease.edit', 'lease.delete', 'lease.post', 'lease.remeasure'],
        'icon' => 'FileSignature',
        'url' => 'leases',
        'child' => [],
    ],
];

<?php

/**
 * Izin back-office pengelolaan akun portal pelanggan/vendor (T5B-PR1, #1292).
 * Dimuat otomatis oleh PermissionSeeder melalui `LoadsModularDefinitions`; migrasi portal juga
 * melakukan `updateOrCreate` yang sama agar instalasi lama tanpa seeder tetap memiliki izin ini.
 */
return [
    [
        'name' => 'portal_accounts',
        'display_name' => 'Akun Portal Pelanggan/Vendor',
        'child' => [
            ['name' => 'portal_accounts.create', 'display_name' => 'Buat Akun Portal Pelanggan/Vendor', 'child' => []],
            ['name' => 'portal_accounts.edit', 'display_name' => 'Ubah Akun Portal Pelanggan/Vendor', 'child' => []],
            ['name' => 'portal_accounts.delete', 'display_name' => 'Hapus Akun Portal Pelanggan/Vendor', 'child' => []],
        ],
    ],
];

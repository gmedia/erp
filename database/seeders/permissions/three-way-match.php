<?php

use App\Models\Permission;

/**
 * Izin modul 3-way match (T8A-PR2, #1640).
 * Dimuat otomatis oleh PermissionSeeder melalui `LoadsModularDefinitions`; migrasi
 * `add_three_way_match_permissions` melakukan `updateOrCreate` yang sama agar instalasi lama
 * tanpa seeder tetap memiliki izin ini.
 *
 * Induk `supplier_bill` sudah didefinisikan di daftar monolitik PermissionSeeder (yang juga
 * memuat anak-anaknya), sehingga izin anak `supplier_bill.approve_match_variance` didaftarkan
 * di sini dengan induk yang sudah ada agar tidak menduplikasi nama induk pada validasi unik.
 */
$supplierBill = Permission::query()->firstOrCreate(
    ['name' => 'supplier_bill'],
    ['display_name' => 'Supplier Bill', 'parent_id' => null],
);

Permission::query()->updateOrCreate(
    ['name' => 'supplier_bill.approve_match_variance'],
    ['display_name' => 'Approve Supplier Bill Match Variance', 'parent_id' => $supplierBill->id],
);

return [
    [
        'name' => 'three_way_match_policy',
        'display_name' => 'Three-Way Match Policy',
        'child' => [
            ['name' => 'three_way_match_policy.manage', 'display_name' => 'Manage Three-Way Match Policy', 'child' => []],
        ],
    ],
];

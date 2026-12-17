<?php

use App\Models\Permission;

/**
 * Izin modul AP OCR (T8A-PR3a, #1646).
 * Dimuat otomatis oleh PermissionSeeder melalui `LoadsModularDefinitions`; migrasi
 * `create_supplier_bill_ocr_jobs_table` melakukan upsert yang sama agar instalasi lama
 * tanpa seeder tetap memiliki izin ini.
 *
 * Induk `supplier_bill` sudah didefinisikan di daftar monolitik PermissionSeeder, sehingga
 * izin anak `supplier_bill.ocr` didaftarkan dengan induk yang sudah ada agar tidak
 * menduplikasi nama induk pada validasi unik.
 */
$supplierBill = Permission::query()->firstOrCreate(
    ['name' => 'supplier_bill'],
    ['display_name' => 'Supplier Bill', 'parent_id' => null],
);

Permission::query()->updateOrCreate(
    ['name' => 'supplier_bill.ocr'],
    ['display_name' => 'Run Supplier Bill OCR', 'parent_id' => $supplierBill->id],
);

return [];

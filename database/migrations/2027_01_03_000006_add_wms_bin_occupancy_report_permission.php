<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin laporan okupansi bin (T5C1-PR7, #1320).
 *
 * Route laporan (`routes/api/reports.php`) dilindungi middleware `permission:wms_bin_occupancy_report`.
 * `RoutePermissionCatalogTest` berjalan dengan `RefreshDatabase` (migrate saja, tanpa
 * `PermissionSeeder`), jadi setiap izin route wajib dibuat oleh migrasi idempoten yang isinya
 * selaras dengan `PermissionSeeder`.
 *
 * Idempoten: `updateOrCreate` per nama, aman dijalankan ulang.
 */
return new class extends Migration
{
    public function up(): void
    {
        Permission::query()->updateOrCreate(
            ['name' => 'wms_bin_occupancy_report'],
            ['display_name' => 'WMS Bin Occupancy Report', 'parent_id' => null],
        );
    }

    public function down(): void
    {
        Permission::query()->where('name', 'wms_bin_occupancy_report')->delete();
    }
};

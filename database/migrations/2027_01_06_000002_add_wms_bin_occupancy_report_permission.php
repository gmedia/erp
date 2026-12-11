<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin laporan okupansi bin gudang (T5C1-PR7, #1320).
 *
 * Route `GET /api/reports/wms-bin-occupancy` dilindungi `permission:wms_bin_occupancy_report`.
 * `RoutePermissionCatalogTest` berjalan dengan `RefreshDatabase` (migrate saja, tanpa
 * `PermissionSeeder`), jadi izin route wajib dibuat oleh migrasi idempoten yang selaras dengan
 * `PermissionSeeder`.
 *
 * Idempoten: `updateOrCreate`.
 */
return new class extends Migration
{
    private const PERMISSION = [
        'name' => 'wms_bin_occupancy_report',
        'display_name' => 'WMS Bin Occupancy Report',
    ];

    public function up(): void
    {
        Permission::query()->updateOrCreate(
            ['name' => self::PERMISSION['name']],
            ['display_name' => self::PERMISSION['display_name'], 'parent_id' => null],
        );
    }

    public function down(): void
    {
        Permission::query()->where('name', self::PERMISSION['name'])->delete();
    }
};

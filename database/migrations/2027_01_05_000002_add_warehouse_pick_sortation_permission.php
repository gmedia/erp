<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin konfirmasi sortasi batch picking (T5C1-PR5, #1318).
 *
 * Migrasi append-only terpisah agar `2027_01_03_000005_add_warehouse_pick_wave_permissions`
 * tetap identik dengan PR #1317. Route `warehouse-pick-waves.confirm-sortation` dilindungi
 * middleware `permission:warehouse_pick_wave.confirm_sortation`, dan `RoutePermissionCatalogTest`
 * berjalan tanpa `PermissionSeeder`, jadi izin ini wajib dibuat migrasi idempoten.
 *
 * Idempoten: `updateOrCreate` per nama, aman dijalankan ulang.
 */
return new class extends Migration
{
    private const PARENT_NAME = 'warehouse_pick_wave';

    private const CHILD_NAME = 'warehouse_pick_wave.confirm_sortation';

    public function up(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => self::PARENT_NAME],
            ['display_name' => 'Warehouse Pick Wave', 'parent_id' => null],
        );

        Permission::query()->updateOrCreate(
            ['name' => self::CHILD_NAME],
            ['display_name' => 'Confirm Warehouse Pick Sortation', 'parent_id' => $parent->id],
        );
    }

    public function down(): void
    {
        Permission::query()->where('name', self::CHILD_NAME)->delete();
    }
};

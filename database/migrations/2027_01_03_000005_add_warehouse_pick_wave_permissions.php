<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin wave picking (T5C1-PR4, #1317).
 *
 * Route `warehouse-pick-waves.*` dilindungi middleware `permission:warehouse_pick_wave*`.
 * `RoutePermissionCatalogTest` berjalan dengan `RefreshDatabase` (migrate saja, tanpa
 * `PermissionSeeder`), jadi setiap izin route wajib dibuat oleh migrasi idempoten yang isinya
 * selaras dengan `PermissionSeeder`.
 *
 * Idempoten: `updateOrCreate` per nama, aman dijalankan ulang.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'warehouse_pick_wave' => [
            'display_name' => 'Warehouse Pick Wave',
            'children' => [
                'warehouse_pick_wave.create' => 'Create Warehouse Pick Wave',
                'warehouse_pick_wave.release' => 'Release Warehouse Pick Wave',
                'warehouse_pick_wave.confirm_pick' => 'Confirm Warehouse Pick Task',
                'warehouse_pick_wave.confirm_sortation' => 'Confirm Warehouse Pick Sortation',
                'warehouse_pick_wave.cancel' => 'Cancel Warehouse Pick Wave',
            ],
        ],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as $parentName => $definition) {
            $parent = Permission::query()->updateOrCreate(
                ['name' => $parentName],
                ['display_name' => $definition['display_name'], 'parent_id' => null],
            );

            foreach ($definition['children'] as $childName => $childDisplayName) {
                Permission::query()->updateOrCreate(
                    ['name' => $childName],
                    ['display_name' => $childDisplayName, 'parent_id' => $parent->id],
                );
            }
        }
    }

    public function down(): void
    {
        $childNames = [];

        foreach (self::PERMISSIONS as $definition) {
            $childNames = [...$childNames, ...array_keys($definition['children'])];
        }

        Permission::query()->whereIn('name', $childNames)->delete();

        foreach (array_keys(self::PERMISSIONS) as $parentName) {
            $parent = Permission::query()->where('name', $parentName)->first();

            if ($parent !== null && ! Permission::query()->where('parent_id', $parent->id)->exists()) {
                $parent->delete();
            }
        }
    }
};

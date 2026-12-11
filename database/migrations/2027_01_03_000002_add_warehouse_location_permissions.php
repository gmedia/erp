<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin hierarki lokasi gudang Zone/Rack/Bin (T5C1-PR1, #1309).
 *
 * Route `warehouse-zones|racks|bins` dilindungi middleware `permission:warehouse_location*`.
 * `RoutePermissionCatalogTest` berjalan dengan `RefreshDatabase` (migrate saja, tanpa
 * `PermissionSeeder`), jadi setiap izin route wajib dibuat oleh migrasi idempoten yang isinya
 * selaras dengan `PermissionSeeder`.
 *
 * Idempoten: `updateOrCreate` per nama, aman dijalankan ulang.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'warehouse_location' => [
            'display_name' => 'Warehouse Location (Zone/Rack/Bin)',
            'children' => [
                'warehouse_location.create' => 'Create Warehouse Location',
                'warehouse_location.edit' => 'Edit Warehouse Location',
                'warehouse_location.delete' => 'Delete Warehouse Location',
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

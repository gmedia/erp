<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin modul subkontrak (T6B-PR5, #1343).
 *
 * Route `subcontract-orders` memakai `permission:subcontract_order*`, route
 * `subcontract-component-issues` memakai `permission:subcontract_component_issue`.
 * `RoutePermissionCatalogTest` berjalan dengan `RefreshDatabase` (migrate saja, tanpa
 * `PermissionSeeder`), jadi izin wajib dibuat oleh migrasi idempoten yang isinya selaras
 * dengan `PermissionSeeder`.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'subcontract_order' => [
            'display_name' => 'Pesanan Subkontrak',
            'children' => [
                'subcontract_order.create' => 'Buat Pesanan Subkontrak',
                'subcontract_order.edit' => 'Ubah Pesanan Subkontrak',
                'subcontract_order.delete' => 'Hapus Pesanan Subkontrak',
            ],
        ],
        'subcontract_component_issue' => [
            'display_name' => 'Pengeluaran Komponen Subkontrak',
            'children' => [],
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

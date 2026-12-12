<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin inspeksi mutu (T6B-PR3, #1334).
 *
 * Route `qc-inspection-plans` dan `qc-inspections` dilindungi middleware
 * `permission:qc_inspection*`. `RoutePermissionCatalogTest` berjalan dengan `RefreshDatabase`
 * (migrate saja, tanpa `PermissionSeeder`), jadi setiap izin route wajib dibuat oleh migrasi
 * idempoten yang isinya selaras dengan `PermissionSeeder`.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'qc_inspection' => [
            'display_name' => 'QC Inspection',
            'children' => [
                'qc_inspection.create' => 'Create QC Inspection',
                'qc_inspection.edit' => 'Edit QC Inspection',
                'qc_inspection.delete' => 'Delete QC Inspection',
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

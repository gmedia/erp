<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin master Work Center dan routing BOM (Track 6B, T6B-PR1, #1332).
 * Idempoten; berpasangan dengan `PermissionSeeder` agar instalasi baru dan existing sama.
 */
return new class extends Migration
{
    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'work_center' => [
            'display_name' => 'Work Center',
            'children' => [
                'work_center.create' => 'Buat Work Center',
                'work_center.edit' => 'Ubah Work Center',
                'work_center.delete' => 'Hapus Work Center',
            ],
        ],
        'bom_routing' => [
            'display_name' => 'Routing BOM',
            'children' => [
                'bom_routing.create' => 'Buat Routing BOM',
                'bom_routing.edit' => 'Ubah Routing BOM',
                'bom_routing.delete' => 'Hapus Routing BOM',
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

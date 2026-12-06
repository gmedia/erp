<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin WMS lanjutan (T2B-PR1, #991):
 * - `product_lot` (create, edit, override_expired)
 * - `product_serial` (edit)
 * - `warehouse_reorder_point` (create, edit, delete)
 * - `landed_cost` (create, edit, post, delete)
 *
 * Idempoten. Tidak diberikan otomatis ke siapa pun; admin memberikannya lewat halaman Permission.
 * down() menghapus anak secara eksplisit lalu induk hanya bila tidak punya anak tersisa
 * (pengecekan parent_id, bukan whereDoesntHave).
 */
return new class extends Migration
{
    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'product_lot' => [
            'display_name' => 'Product Lot',
            'children' => [
                'product_lot.create' => 'Create Product Lot',
                'product_lot.edit' => 'Edit Product Lot',
                'product_lot.override_expired' => 'Override Expired Product Lot',
            ],
        ],
        'product_serial' => [
            'display_name' => 'Product Serial',
            'children' => [
                'product_serial.edit' => 'Edit Product Serial',
            ],
        ],
        'warehouse_reorder_point' => [
            'display_name' => 'Warehouse Reorder Point',
            'children' => [
                'warehouse_reorder_point.create' => 'Create Warehouse Reorder Point',
                'warehouse_reorder_point.edit' => 'Edit Warehouse Reorder Point',
                'warehouse_reorder_point.delete' => 'Delete Warehouse Reorder Point',
            ],
        ],
        'landed_cost' => [
            'display_name' => 'Landed Cost',
            'children' => [
                'landed_cost.create' => 'Create Landed Cost',
                'landed_cost.edit' => 'Edit Landed Cost',
                'landed_cost.post' => 'Post Landed Cost',
                'landed_cost.delete' => 'Delete Landed Cost',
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

            if ($parent === null) {
                continue;
            }

            $hasRemainingChildren = Permission::query()->where('parent_id', $parent->id)->exists();

            if (! $hasRemainingChildren) {
                $parent->delete();
            }
        }
    }
};

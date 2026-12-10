<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Backfill izin WMS lokasi & aturan putaway (T5C1-PR1/#1309, T5C1-PR2/#1310) untuk instalasi
 * yang hanya menjalankan migrasi tanpa seeder. Idempoten; tidak diberikan otomatis ke siapa pun.
 */
return new class extends Migration
{
    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const GROUPS = [
        'warehouse_location' => [
            'display_name' => 'Warehouse Location (Zone/Rack/Bin)',
            'children' => [
                'warehouse_location.create' => 'Create Warehouse Location',
                'warehouse_location.edit' => 'Edit Warehouse Location',
                'warehouse_location.delete' => 'Delete Warehouse Location',
            ],
        ],
        'warehouse_putaway_rule' => [
            'display_name' => 'Warehouse Putaway Rule',
            'children' => [
                'warehouse_putaway_rule.create' => 'Create Warehouse Putaway Rule',
                'warehouse_putaway_rule.edit' => 'Edit Warehouse Putaway Rule',
                'warehouse_putaway_rule.delete' => 'Delete Warehouse Putaway Rule',
            ],
        ],
    ];

    public function up(): void
    {
        foreach (self::GROUPS as $parentName => $group) {
            $parent = Permission::query()->updateOrCreate(
                ['name' => $parentName],
                ['display_name' => $group['display_name'], 'parent_id' => null],
            );

            foreach ($group['children'] as $childName => $displayName) {
                Permission::query()->updateOrCreate(
                    ['name' => $childName],
                    ['display_name' => $displayName, 'parent_id' => $parent->id],
                );
            }
        }
    }

    public function down(): void
    {
        foreach (self::GROUPS as $parentName => $group) {
            Permission::query()->whereIn('name', array_keys($group['children']))->delete();
            Permission::query()->where('name', $parentName)->delete();
        }
    }
};

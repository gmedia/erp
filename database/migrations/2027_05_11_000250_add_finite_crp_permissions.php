<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin modul Finite Capacity Scheduling / CRP (T9B-PR1, #1676).
 *
 * Aditif dan idempoten. Tidak diberikan otomatis ke siapa pun; admin memberikannya
 * lewat halaman Permission. `down()` menghapus anak lebih dahulu lalu induk.
 */
return new class extends Migration
{
    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'finite_crp' => [
            'display_name' => 'Finite Capacity Scheduling',
            'children' => [
                'finite_crp.create' => 'Create Finite CRP Run',
                'finite_crp.apply' => 'Apply Finite CRP Run',
                'finite_crp.delete' => 'Delete Finite CRP Run',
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
        Permission::query()->whereIn('name', [
            'finite_crp.create',
            'finite_crp.apply',
            'finite_crp.delete',
        ])->delete();

        Permission::query()->where('name', 'finite_crp')->delete();
    }
};

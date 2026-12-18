<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin modul Engineering Change Orders (PLM / T9B-PR5, #1677).
 *
 * Aditif dan idempoten. Tidak diberikan otomatis ke siapa pun; admin memberikannya
 * lewat halaman Permission. `down()` menghapus anak lalu induk.
 */
return new class extends Migration
{
    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'plm_eco' => [
            'display_name' => 'Engineering Change Orders',
            'children' => [
                'plm_eco.create' => 'Create Engineering Change Order',
                'plm_eco.edit' => 'Edit Engineering Change Order',
                'plm_eco.approve' => 'Approve Engineering Change Order',
                'plm_eco.apply' => 'Apply Engineering Change Order',
                'plm_eco.delete' => 'Delete Engineering Change Order',
            ],
        ],
    ];

    /**
     * @var list<string>
     */
    private const CHILD_NAMES = [
        'plm_eco.create',
        'plm_eco.edit',
        'plm_eco.approve',
        'plm_eco.apply',
        'plm_eco.delete',
    ];

    /**
     * @var list<string>
     */
    private const PARENT_NAMES = ['plm_eco'];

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
        Permission::query()->whereIn('name', self::CHILD_NAMES)->delete();
        Permission::query()->whereIn('name', self::PARENT_NAMES)->delete();
    }
};

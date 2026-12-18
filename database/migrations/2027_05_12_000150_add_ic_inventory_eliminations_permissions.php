<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin modul eliminasi laba persediaan antar perusahaan (T9A-PR4, #1681).
 *
 * Idempoten; tidak diberikan otomatis ke pengguna mana pun. down() hanya memakai
 * query/whereIn/where/delete agar lolos validator migrasi izin core_additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => 'ic_inventory_elimination'],
            ['display_name' => 'Intercompany Inventory Elimination', 'parent_id' => null],
        );

        foreach ([
            'ic_inventory_elimination.create' => 'Create Intercompany Inventory Elimination',
            'ic_inventory_elimination.edit' => 'Edit Intercompany Inventory Elimination',
            'ic_inventory_elimination.delete' => 'Delete Intercompany Inventory Elimination',
        ] as $name => $displayName) {
            Permission::query()->updateOrCreate(
                ['name' => $name],
                ['display_name' => $displayName, 'parent_id' => $parent->id],
            );
        }
    }

    public function down(): void
    {
        Permission::query()->whereIn('name', [
            'ic_inventory_elimination.create',
            'ic_inventory_elimination.edit',
            'ic_inventory_elimination.delete',
        ])->delete();

        Permission::query()->where('name', 'ic_inventory_elimination')->delete();
    }
};

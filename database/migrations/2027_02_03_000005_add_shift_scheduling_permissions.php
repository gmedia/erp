<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin penjadwalan shift kompleks (T6D-PR5, #1395).
 *
 * Idempoten dan selaras dengan `PermissionSeeder`. `RoutePermissionCatalogTest` berjalan dengan
 * `RefreshDatabase` tanpa seeder, jadi izin wajib dibuat oleh migrasi ini.
 */
return new class extends Migration
{
    /**
     * @var array<string, string>
     */
    private const CHILDREN = [
        'shift_schedule.pattern.create' => 'Create Shift Pattern',
        'shift_schedule.pattern.edit' => 'Edit Shift Pattern',
        'shift_schedule.pattern.delete' => 'Delete Shift Pattern',
        'shift_schedule.rotation.create' => 'Create Shift Rotation',
        'shift_schedule.rotation.edit' => 'Edit Shift Rotation',
        'shift_schedule.rotation.delete' => 'Delete Shift Rotation',
        'shift_schedule.swap.create' => 'Create Shift Swap',
        'shift_schedule.swap.edit' => 'Edit Shift Swap',
        'shift_schedule.swap.delete' => 'Delete Shift Swap',
    ];

    private const PARENT = 'shift_schedule';

    public function up(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => self::PARENT],
            ['display_name' => 'Shift Schedule', 'parent_id' => null],
        );

        foreach (self::CHILDREN as $name => $displayName) {
            Permission::query()->updateOrCreate(
                ['name' => $name],
                ['display_name' => $displayName, 'parent_id' => $parent->id],
            );
        }
    }

    public function down(): void
    {
        Permission::query()->whereIn('name', array_keys(self::CHILDREN))->delete();

        $parent = Permission::query()->where('name', self::PARENT)->first();

        if ($parent !== null && ! Permission::query()->where('parent_id', $parent->id)->exists()) {
            $parent->delete();
        }
    }
};

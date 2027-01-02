<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Permissions for preventive asset maintenance schedules (#2293).
 * Idempotent and not auto-granted to any user or role.
 */
return new class extends Migration
{
    private const PARENT = 'asset_maintenance_schedule';

    /** @var array<string, string> */
    private const CHILDREN = [
        'asset_maintenance_schedule.create' => 'Create Asset Maintenance Schedule',
        'asset_maintenance_schedule.edit' => 'Edit Asset Maintenance Schedule',
        'asset_maintenance_schedule.delete' => 'Delete Asset Maintenance Schedule',
    ];

    public function up(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => self::PARENT],
            ['display_name' => 'Asset Maintenance Schedules', 'parent_id' => null],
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
        Permission::query()->where('name', self::PARENT)->delete();
    }
};

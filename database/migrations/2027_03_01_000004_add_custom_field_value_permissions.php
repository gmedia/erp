<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin nilai field kustom (T6A-PR3, #1415). Anak `custom_field` (induk yang sudah ada dari PR1):
 * baca nilai = `custom_field.value.view`; tulis nilai = `custom_field.value.edit`.
 * Idempoten (`updateOrCreate`) dan selaras dengan `PermissionSeeder`.
 */
return new class extends Migration
{
    private const PARENT = 'custom_field';

    /**
     * @var array<string, string> permission => display name
     */
    private const CHILDREN = [
        'custom_field.value.view' => 'View Custom Field Values',
        'custom_field.value.edit' => 'Edit Custom Field Values',
    ];

    public function up(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => self::PARENT],
            ['display_name' => 'Custom Field', 'parent_id' => null],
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
    }
};

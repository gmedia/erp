<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin definisi field kustom (T6A-PR1, #1413). `custom_field` (induk) dengan anak create|edit|delete.
 * Idempoten (`updateOrCreate`) dan selaras dengan `PermissionSeeder`.
 */
return new class extends Migration
{
    private const PARENT = 'custom_field';

    /**
     * @var array<string, string> permission => display name
     */
    private const CHILDREN = [
        'custom_field.definition.create' => 'Create Custom Field Definition',
        'custom_field.definition.edit' => 'Edit Custom Field Definition',
        'custom_field.definition.delete' => 'Delete Custom Field Definition',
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

        $parent = Permission::query()->where('name', self::PARENT)->first();

        if ($parent !== null && ! Permission::query()->where('parent_id', $parent->id)->exists()) {
            $parent->delete();
        }
    }
};

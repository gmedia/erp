<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin Giro Mundur / Post-Dated Check (T7B1-PR4, #1585):
 * - `post_dated_check` (+ create/edit)
 *
 * Idempoten. Tidak diberikan otomatis ke siapa pun; admin memberikannya lewat halaman Permission.
 * down() menghapus anak secara eksplisit lalu induk hanya bila tidak punya anak tersisa.
 */
return new class extends Migration
{
    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'post_dated_check' => [
            'display_name' => 'Post-Dated Check',
            'children' => [
                'post_dated_check.create' => 'Create Post-Dated Check',
                'post_dated_check.edit' => 'Edit Post-Dated Check',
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

<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin Akuntansi Sewa PSAK 73 (T9A-PR6, #1675):
 * - `lease` (+ create/edit/delete/post/remeasure)
 *
 * Idempoten. Tidak diberikan otomatis ke siapa pun; admin memberikannya lewat halaman Permission.
 * down() menghapus anak secara eksplisit lalu induk.
 */
return new class extends Migration
{
    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'lease' => [
            'display_name' => 'Lease Accounting (PSAK 73)',
            'children' => [
                'lease.create' => 'Create Lease Contract',
                'lease.edit' => 'Edit Lease Contract',
                'lease.delete' => 'Delete Lease Contract',
                'lease.post' => 'Post Lease Contract',
                'lease.remeasure' => 'Remeasure Lease Contract',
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
            'lease.create',
            'lease.edit',
            'lease.delete',
            'lease.post',
            'lease.remeasure',
        ])->delete();

        Permission::query()->where('name', 'lease')->delete();
    }
};

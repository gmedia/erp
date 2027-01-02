<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin Recurring Documents (#2353):
 * - `recurring_document` (+ create/edit/delete/run)
 *
 * Idempoten. Tidak diberikan otomatis ke siapa pun; admin memberikannya lewat halaman Permission.
 * down() menghapus anak secara eksplisit lalu induk.
 */
return new class extends Migration
{
    private const PARENT = 'recurring_document';

    /**
     * @var array<string, string>
     */
    private const CHILDREN = [
        'recurring_document.create' => 'Create Recurring Document',
        'recurring_document.edit' => 'Edit Recurring Document',
        'recurring_document.delete' => 'Delete Recurring Document',
        'recurring_document.run' => 'Run Recurring Document',
    ];

    public function up(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => self::PARENT],
            ['display_name' => 'Recurring Documents', 'parent_id' => null],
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

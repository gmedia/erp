<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin Blanket Purchase Agreements (#2304):
 * - `blanket_agreement` (+ create/edit/delete/activate/release/close)
 *
 * Idempoten. Tidak diberikan otomatis ke siapa pun; admin memberikannya lewat halaman Permission.
 * down() menghapus anak secara eksplisit lalu induk.
 */
return new class extends Migration
{
    private const PARENT = 'blanket_agreement';

    /**
     * @var array<string, string>
     */
    private const CHILDREN = [
        'blanket_agreement.create' => 'Create Blanket Purchase Agreement',
        'blanket_agreement.edit' => 'Edit Blanket Purchase Agreement',
        'blanket_agreement.delete' => 'Delete Blanket Purchase Agreement',
        'blanket_agreement.activate' => 'Activate Blanket Purchase Agreement',
        'blanket_agreement.release' => 'Release Blanket Purchase Agreement',
        'blanket_agreement.close' => 'Close Blanket Purchase Agreement',
    ];

    public function up(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => self::PARENT],
            ['display_name' => 'Blanket Purchase Agreement', 'parent_id' => null],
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

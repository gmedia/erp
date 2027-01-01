<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin pengelolaan Ukuran Kinerja Tetapan Manajemen (UKTM / MPM) PSAK 118 (#2287).
 * Idempoten dan tidak diberikan otomatis ke paket izin bawaan.
 */
return new class extends Migration
{
    private const PARENT = 'management_performance_measure';

    /** @var array<string, string> */
    private const CHILDREN = [
        'management_performance_measure.create' => 'Create Management Performance Measures',
        'management_performance_measure.edit' => 'Edit Management Performance Measures',
        'management_performance_measure.delete' => 'Delete Management Performance Measures',
    ];

    public function up(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => self::PARENT],
            ['display_name' => 'Management Performance Measures', 'parent_id' => null],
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

<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Menambah permission Asisten AI (F0a-1):
 * - `assistant.use`   : memakai asisten. TIDAK diberikan otomatis ke karyawan biasa.
 * - `assistant.admin` : monitoring metadata, kuota, dan audit tool call asisten.
 *
 * Idempoten. Kedua permission tidak diberikan ke siapa pun di sini; admin memberikannya
 * lewat halaman Permission.
 */
return new class extends Migration
{
    public function up(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => 'assistant'],
            ['display_name' => 'Asisten AI', 'parent_id' => null],
        );

        Permission::query()->updateOrCreate(
            ['name' => 'assistant.use'],
            ['display_name' => 'Gunakan Asisten AI', 'parent_id' => $parent->id],
        );

        Permission::query()->updateOrCreate(
            ['name' => 'assistant.admin'],
            ['display_name' => 'Monitoring Asisten AI', 'parent_id' => $parent->id],
        );
    }

    public function down(): void
    {
        Permission::query()->whereIn('name', ['assistant.use', 'assistant.admin'])->delete();
        Permission::query()->where('name', 'assistant')->whereDoesntHave('children')->delete();
    }
};

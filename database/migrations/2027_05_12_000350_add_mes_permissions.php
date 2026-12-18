<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin modul Shop-Floor Tablet MES (T9B-PR7, #1684):
 * - `mes` (Shop-Floor Tablet MES)
 * - `mes.operate`, `mes.complete`, `mes.manage` sebagai anak ber-parent `mes`.
 *
 * Idempoten. Tidak diberikan otomatis ke siapa pun; admin memberikannya lewat halaman Permission.
 * down() menghapus anak lebih dulu lalu induk memakai query delete murni.
 */
return new class extends Migration
{
    public function up(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => 'mes'],
            ['display_name' => 'Shop-Floor Tablet MES', 'parent_id' => null],
        );

        Permission::query()->updateOrCreate(
            ['name' => 'mes.operate'],
            ['display_name' => 'Operate Shop-Floor Tablet MES', 'parent_id' => $parent->id],
        );

        Permission::query()->updateOrCreate(
            ['name' => 'mes.complete'],
            ['display_name' => 'Complete Shop-Floor Production Orders', 'parent_id' => $parent->id],
        );

        Permission::query()->updateOrCreate(
            ['name' => 'mes.manage'],
            ['display_name' => 'Manage Shop-Floor Tablet MES', 'parent_id' => $parent->id],
        );
    }

    public function down(): void
    {
        Permission::query()->whereIn('name', ['mes.operate', 'mes.complete', 'mes.manage'])->delete();
        Permission::query()->where('name', 'mes')->delete();
    }
};

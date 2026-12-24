<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin `user.reset_two_factor` di bawah induk `user` (#2083). Idempoten.
 *
 * Tidak diberikan ke siapa pun: pemegangnya bisa melepas lapisan keamanan akun orang lain. `down()` tidak menghapus
 * induk `user`, karena induk itu sudah ada sebelum migrasi ini.
 */
return new class extends Migration
{
    public function up(): void
    {
        $user = Permission::query()->firstOrCreate(
            ['name' => 'user'],
            ['display_name' => 'User', 'parent_id' => null],
        );

        Permission::query()->updateOrCreate(
            ['name' => 'user.reset_two_factor'],
            ['display_name' => 'Reset User Two-Factor Authentication', 'parent_id' => $user->id],
        );
    }

    public function down(): void
    {
        Permission::query()->where('name', 'user.reset_two_factor')->delete();
    }
};

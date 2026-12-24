<?php

use App\Models\Permission;

/**
 * Izin reset 2FA pengguna lain (#2083). Induk `user` sudah ada di daftar monolitik PermissionSeeder, jadi anaknya
 * didaftarkan di sini tanpa mengulang nama induk. Migrasi `add_user_reset_two_factor_permission` menambah baris yang
 * sama untuk instalasi lama.
 */
$user = Permission::query()->firstOrCreate(
    ['name' => 'user'],
    ['display_name' => 'User', 'parent_id' => null],
);

Permission::query()->updateOrCreate(
    ['name' => 'user.reset_two_factor'],
    ['display_name' => 'Reset User Two-Factor Authentication', 'parent_id' => $user->id],
);

return [];

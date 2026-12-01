<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Menambah permission `system_health.backup_download` (anak `system_health`) pada
 * instalasi yang sudah berjalan. Arsip backup berisi seluruh database termasuk data
 * pribadi dan hash password, jadi unduhan butuh izin khusus.
 *
 * Idempoten. Permission ini TIDAK diberikan otomatis ke pemegang izin lain; admin
 * memberikannya manual lewat halaman Permission.
 */
return new class extends Migration
{
    private const PERMISSION_NAME = 'system_health.backup_download';

    public function up(): void
    {
        $parent = Permission::query()->firstOrCreate(
            ['name' => 'system_health'],
            ['display_name' => 'System Health', 'parent_id' => null],
        );

        Permission::query()->updateOrCreate(
            ['name' => self::PERMISSION_NAME],
            ['display_name' => 'Download Backup Archive', 'parent_id' => $parent->id],
        );
    }

    public function down(): void
    {
        Permission::query()->where('name', self::PERMISSION_NAME)->delete();
    }
};

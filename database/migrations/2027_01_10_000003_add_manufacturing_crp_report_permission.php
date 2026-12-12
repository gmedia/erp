<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin laporan Capacity Requirements Planning (Track 6B, T6B-PR2, #1333).
 * Idempoten; berpasangan dengan `PermissionSeeder` agar instalasi baru dan existing sama.
 */
return new class extends Migration
{
    private const PERMISSION = 'manufacturing_crp_report';

    private const DISPLAY_NAME = 'Capacity Requirements Planning (CRP)';

    public function up(): void
    {
        Permission::query()->updateOrCreate(
            ['name' => self::PERMISSION],
            ['display_name' => self::DISPLAY_NAME, 'parent_id' => null],
        );
    }

    public function down(): void
    {
        $permission = Permission::query()->where('name', self::PERMISSION)->first();

        if ($permission !== null && ! Permission::query()->where('parent_id', $permission->id)->exists()) {
            $permission->delete();
        }
    }
};

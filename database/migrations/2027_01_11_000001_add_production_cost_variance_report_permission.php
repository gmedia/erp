<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin laporan Standard-vs-Actual Production Cost Variance (Track 6B, T6B-PR7, #1345).
 * Idempoten; berpasangan dengan `PermissionSeeder` agar instalasi baru dan existing sama.
 */
return new class extends Migration
{
    private const PERMISSION = 'production_cost_variance_report';

    private const DISPLAY_NAME = 'Production Cost Variance Report';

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

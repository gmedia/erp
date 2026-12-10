<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * BHC-PR5 (#1222): izin `business_health_check.view` untuk BusinessHealthSummaryTool (dan endpoint BHC-PR6).
 * Idempoten; selaras entri di PermissionSeeder.
 */
return new class extends Migration
{
    private const PARENT = 'business_health_check';

    private const CHILD = 'business_health_check.view';

    public function up(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => self::PARENT],
            ['display_name' => 'Business Health Check', 'parent_id' => null],
        );

        Permission::query()->updateOrCreate(
            ['name' => self::CHILD],
            ['display_name' => 'Lihat Business Health Check', 'parent_id' => $parent->id],
        );
    }

    public function down(): void
    {
        Permission::query()->where('name', self::CHILD)->delete();

        $parent = Permission::query()->where('name', self::PARENT)->first();

        if ($parent !== null && ! Permission::query()->where('parent_id', $parent->id)->exists()) {
            $parent->delete();
        }
    }
};

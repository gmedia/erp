<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * BHC-PR6 (#1225): izin `business_health_check.create` (buat snapshot) dan `business_health_check.export` (unduh PDF).
 * Idempoten; selaras entri di PermissionSeeder. Tidak diberikan otomatis ke siapa pun.
 */
return new class extends Migration
{
    private const PARENT = 'business_health_check';

    /**
     * @var array<string, string>
     */
    private const CHILDREN = [
        'business_health_check.create' => 'Buat Business Health Check',
        'business_health_check.export' => 'Ekspor PDF Business Health Check',
    ];

    public function up(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => self::PARENT],
            ['display_name' => 'Business Health Check', 'parent_id' => null],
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
    }
};

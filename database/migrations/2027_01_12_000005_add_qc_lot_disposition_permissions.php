<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin disposisi status lot inspeksi mutu (T6B-PR4, #1335).
 *
 * Endpoint karantina/rilis/tolak dan riwayat disposisi dilindungi middleware
 * `permission:qc_lot_disposition`. `RoutePermissionCatalogTest` berjalan dengan migrate saja
 * (tanpa `PermissionSeeder`), jadi migrasi ini idempoten dan selaras dengan seeder.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'qc_lot_disposition' => [
            'display_name' => 'QC Lot Disposition',
            'children' => [],
        ],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as $name => $definition) {
            Permission::query()->updateOrCreate(
                ['name' => $name],
                ['display_name' => $definition['display_name'], 'parent_id' => null],
            );
        }
    }

    public function down(): void
    {
        Permission::query()->whereIn('name', array_keys(self::PERMISSIONS))->delete();
    }
};

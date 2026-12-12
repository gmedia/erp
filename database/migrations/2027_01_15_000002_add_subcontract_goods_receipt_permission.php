<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin penerimaan barang jadi subkontrak (T6B-PR6, #1344).
 *
 * Route `POST subcontract-orders/{subcontractOrder}/receive` memakai
 * `permission:subcontract_goods_receipt`. `RoutePermissionCatalogTest` berjalan dengan
 * `RefreshDatabase` (migrate saja, tanpa `PermissionSeeder`), jadi izin wajib dibuat oleh
 * migrasi idempoten yang isinya selaras dengan `PermissionSeeder`.
 */
return new class extends Migration
{
    private const PARENT = 'subcontract_goods_receipt';

    private const DISPLAY_NAME = 'Penerimaan Barang Jadi Subkontrak';

    public function up(): void
    {
        Permission::query()->updateOrCreate(
            ['name' => self::PARENT],
            ['display_name' => self::DISPLAY_NAME, 'parent_id' => null],
        );
    }

    public function down(): void
    {
        $parent = Permission::query()->where('name', self::PARENT)->first();

        if ($parent !== null && ! Permission::query()->where('parent_id', $parent->id)->exists()) {
            $parent->delete();
        }
    }
};

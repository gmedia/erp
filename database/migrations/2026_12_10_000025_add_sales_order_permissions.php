<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin Pesanan Penjualan (T1B-PR6, blueprint §4.3):
 * - `sales_order` (+ create/edit/delete/approve/override_credit).
 *
 * `sales_quotation.convert` sudah dibuat oleh migrasi 000021 dan tidak ditambahkan ulang di sini.
 *
 * Idempoten. Tidak diberikan otomatis ke siapa pun; admin memberikannya lewat halaman Permission.
 * down() menghapus anak secara eksplisit lalu induk hanya bila tidak punya anak tersisa
 * (pengecekan parent_id, bukan whereDoesntHave).
 */
return new class extends Migration
{
    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'sales_order' => [
            'display_name' => 'Sales Order',
            'children' => [
                'sales_order.create' => 'Create Sales Order',
                'sales_order.edit' => 'Edit Sales Order',
                'sales_order.delete' => 'Delete Sales Order',
                'sales_order.approve' => 'Approve Sales Order',
                'sales_order.override_credit' => 'Override Sales Order Credit Limit',
            ],
        ],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as $parentName => $definition) {
            $parent = Permission::query()->updateOrCreate(
                ['name' => $parentName],
                ['display_name' => $definition['display_name'], 'parent_id' => null],
            );

            foreach ($definition['children'] as $childName => $childDisplayName) {
                Permission::query()->updateOrCreate(
                    ['name' => $childName],
                    ['display_name' => $childDisplayName, 'parent_id' => $parent->id],
                );
            }
        }
    }

    public function down(): void
    {
        $childNames = [];

        foreach (self::PERMISSIONS as $definition) {
            $childNames = [...$childNames, ...array_keys($definition['children'])];
        }

        Permission::query()->whereIn('name', $childNames)->delete();

        foreach (array_keys(self::PERMISSIONS) as $parentName) {
            $parent = Permission::query()->where('name', $parentName)->first();

            if ($parent === null) {
                continue;
            }

            $hasRemainingChildren = Permission::query()->where('parent_id', $parent->id)->exists();

            if (! $hasRemainingChildren) {
                $parent->delete();
            }
        }
    }
};

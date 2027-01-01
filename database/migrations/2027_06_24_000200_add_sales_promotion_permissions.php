<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin Deterministic Sales Promotions & Coupon Engine (#2302):
 * - `sales_promotion` (+ create/edit/delete/redeem)
 *
 * Idempoten dan aditif. Tidak diberikan otomatis ke siapa pun; admin memberikannya lewat
 * halaman Permission atau paket izin. `down()` menghapus anak lalu induk.
 */
return new class extends Migration
{
    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'sales_promotion' => [
            'display_name' => 'Sales Promotion',
            'children' => [
                'sales_promotion.create' => 'Create Sales Promotion',
                'sales_promotion.edit' => 'Edit Sales Promotion',
                'sales_promotion.delete' => 'Delete Sales Promotion',
                'sales_promotion.redeem' => 'Redeem Sales Promotion',
            ],
        ],
    ];

    /**
     * @var list<string>
     */
    private const CHILD_NAMES = [
        'sales_promotion.create',
        'sales_promotion.edit',
        'sales_promotion.delete',
        'sales_promotion.redeem',
    ];

    /**
     * @var list<string>
     */
    private const PARENT_NAMES = ['sales_promotion'];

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
        Permission::query()->whereIn('name', self::CHILD_NAMES)->delete();
        Permission::query()->whereIn('name', self::PARENT_NAMES)->delete();
    }
};

<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Menambah permission harga produk V2 (#960) agar route `permission:product_price*`
 * tersedia setelah `migrate` saja, tanpa bergantung pada PermissionSeeder.
 *
 * Idempoten (updateOrCreate). Permission tidak diberikan ke role/karyawan mana pun di sini;
 * admin memberikannya lewat halaman Permission.
 */
return new class extends Migration
{
    public function up(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => 'product_price'],
            ['display_name' => 'Product Price', 'parent_id' => null],
        );

        $children = [
            'product_price.create' => 'Create Product Price',
            'product_price.edit' => 'Edit Product Price',
            'product_price.delete' => 'Delete Product Price',
        ];

        foreach ($children as $name => $displayName) {
            Permission::query()->updateOrCreate(
                ['name' => $name],
                ['display_name' => $displayName, 'parent_id' => $parent->id],
            );
        }
    }

    public function down(): void
    {
        Permission::query()
            ->whereIn('name', ['product_price.create', 'product_price.edit', 'product_price.delete'])
            ->delete();

        $parentId = Permission::query()->where('name', 'product_price')->value('id');

        if ($parentId !== null && ! Permission::query()->where('parent_id', $parentId)->exists()) {
            Permission::query()->whereKey($parentId)->delete();
        }
    }
};

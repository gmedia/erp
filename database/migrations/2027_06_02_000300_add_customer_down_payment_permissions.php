<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin uang muka pelanggan (#2096): `customer_down_payment` (+ create/edit/delete).
 *
 * Idempoten. Tidak diberikan otomatis ke siapa pun; admin memberikannya lewat halaman Permission.
 */
return new class extends Migration
{
    private const PARENT = 'customer_down_payment';

    private const CHILDREN = [
        'customer_down_payment.create' => 'Create Customer Down Payment',
        'customer_down_payment.edit' => 'Edit Customer Down Payment',
        'customer_down_payment.delete' => 'Delete Customer Down Payment',
    ];

    public function up(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => self::PARENT],
            ['display_name' => 'Customer Down Payment', 'parent_id' => null],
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
        Permission::query()->where('name', self::PARENT)->delete();
    }
};

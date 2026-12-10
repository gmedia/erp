<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin endpoint payment intent (T5B-PG-PR5, #1210). Idempoten; tidak diberikan otomatis ke siapa pun.
 * Berpasangan dengan `PermissionSeeder` agar instalasi baru dan existing sama.
 */
return new class extends Migration
{
    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'payment_intent' => [
            'display_name' => 'Pembayaran Online (Payment Intent)',
            'children' => [
                'payment_intent.create' => 'Terbitkan Instruksi Pembayaran Online',
                'payment_intent.cancel' => 'Batalkan Instruksi Pembayaran Online',
                'payment_intent.inquire' => 'Cek Status Pembayaran Online',
                'payment_intent.replay' => 'Replay Pelunasan Pembayaran Online',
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

            if ($parent !== null && ! Permission::query()->where('parent_id', $parent->id)->exists()) {
                $parent->delete();
            }
        }
    }
};

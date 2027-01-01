<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin modul Purchase RFQ / perbandingan penawaran (#2300).
 *
 * Aditif dan idempoten. Migrasi membuat baris izin; paket izin pembelian
 * (`PermissionPresetSeeder`) dan sinkronisasi admin memberi aksesnya.
 * `down()` menghapus anak lalu induk.
 */
return new class extends Migration
{
    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'purchase_rfq' => [
            'display_name' => 'Purchase RFQ',
            'children' => [
                'purchase_rfq.create' => 'Create Purchase RFQ',
                'purchase_rfq.edit' => 'Edit Purchase RFQ',
                'purchase_rfq.delete' => 'Delete Purchase RFQ',
                'purchase_rfq.award' => 'Award Purchase RFQ',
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
        Permission::query()->whereIn('name', [
            'purchase_rfq.create',
            'purchase_rfq.edit',
            'purchase_rfq.delete',
            'purchase_rfq.award',
        ])->delete();

        Permission::query()->where('name', 'purchase_rfq')->delete();
    }
};

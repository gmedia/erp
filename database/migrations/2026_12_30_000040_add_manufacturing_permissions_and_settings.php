<?php

use App\Models\Permission;
use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * Fondasi Manufaktur (Phase 4, T4B-PR1, #1071):
 * - Izin granular BOM, Production Order, dan MRP Run.
 * - Setting akun GL manufaktur (WIP, overhead dibebankan, selisih biaya produksi). Nilai kosong
 *   = belum diatur; CoaSeeder mengisinya hanya bila masih kosong.
 *
 * Idempoten. Izin tidak diberikan otomatis ke siapa pun; admin memberikannya lewat halaman Permission.
 */
return new class extends Migration
{
    /**
     * Parent => anak. Dipakai juga oleh down() agar penghapusan eksplisit per parent.
     *
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'bom' => [
            'display_name' => 'Bill of Materials',
            'children' => [
                'bom.create' => 'Buat Bill of Materials',
                'bom.edit' => 'Ubah Bill of Materials',
                'bom.delete' => 'Hapus Bill of Materials',
            ],
        ],
        'production_order' => [
            'display_name' => 'Perintah Produksi',
            'children' => [
                'production_order.create' => 'Buat Perintah Produksi',
                'production_order.edit' => 'Ubah Perintah Produksi',
                'production_order.delete' => 'Hapus Perintah Produksi',
                'production_order.release' => 'Rilis Perintah Produksi',
                'production_order.approve' => 'Setujui Perintah Produksi',
                'production_order.consume' => 'Konsumsi Material Produksi',
                'production_order.complete' => 'Selesaikan Perintah Produksi',
                'production_order.reverse' => 'Balik Perintah Produksi',
            ],
        ],
        'mrp_run' => [
            'display_name' => 'Perencanaan Kebutuhan Material (MRP)',
            'children' => [
                'mrp_run.create' => 'Buat MRP Run',
                'mrp_run.generate' => 'Hasilkan Rekomendasi MRP',
            ],
        ],
    ];

    private const SETTING_KEYS = [
        'manufacturing_wip_account_id',
        'manufacturing_overhead_applied_account_id',
        'manufacturing_variance_account_id',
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

        foreach (self::SETTING_KEYS as $key) {
            Setting::query()->firstOrCreate(
                ['key' => $key],
                [
                    'group' => 'accounting',
                    'value' => null,
                    'type' => 'string',
                ]
            );
        }
    }

    public function down(): void
    {
        Setting::query()->whereIn('key', self::SETTING_KEYS)->delete();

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

            if (! Permission::query()->where('parent_id', $parent->id)->exists()) {
                $parent->delete();
            }
        }
    }
};

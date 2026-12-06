<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin granular multi-currency FX (T2A-PR1, #990):
 * - `currency` (+ edit)                              : master mata uang.
 * - `exchange_rate` (+ create/edit/delete)           : kurs KMK & PSAK 10.
 * - `fx_revaluation` (+ create/post/reverse)         : revaluasi selisih kurs (fase berikutnya).
 *
 * Idempoten. Tidak diberikan otomatis ke siapa pun; admin memberikannya lewat halaman Permission.
 */
return new class extends Migration
{
    /**
     * Parent => anak. Dipakai juga oleh down() agar penghapusan eksplisit per parent.
     *
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'currency' => [
            'display_name' => 'Mata Uang',
            'children' => [
                'currency.edit' => 'Ubah Mata Uang',
            ],
        ],
        'exchange_rate' => [
            'display_name' => 'Kurs',
            'children' => [
                'exchange_rate.create' => 'Buat Kurs',
                'exchange_rate.edit' => 'Ubah Kurs',
                'exchange_rate.delete' => 'Hapus Kurs',
            ],
        ],
        'fx_revaluation' => [
            'display_name' => 'Revaluasi Kurs',
            'children' => [
                'fx_revaluation.create' => 'Buat Revaluasi Kurs',
                'fx_revaluation.post' => 'Posting Revaluasi Kurs',
                'fx_revaluation.reverse' => 'Balik Revaluasi Kurs',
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

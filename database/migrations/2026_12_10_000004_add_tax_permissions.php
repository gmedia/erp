<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin granular master & pelaporan pajak (T1A-PR2, blueprint §5.3):
 * - `tax_master` (+ create/edit/delete/approve_u6) : master TaxGroup & TaxRule, gerbang persetujuan U6.
 * - `tax_report` (+ create/edit/delete)           : Faktur Pajak, Bukti Potong, Laporan SPT (fase berikutnya).
 * - `coretax_export` (+ create)                   : antrean & unduh batch ekspor Coretax (fase berikutnya).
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
        'tax_master' => [
            'display_name' => 'Master Pajak',
            'children' => [
                'tax_master.create' => 'Buat Master Pajak',
                'tax_master.edit' => 'Ubah Master Pajak',
                'tax_master.delete' => 'Hapus Master Pajak',
                'tax_master.approve_u6' => 'Setujui Aturan Pajak (U6)',
            ],
        ],
        'tax_report' => [
            'display_name' => 'Laporan Pajak',
            'children' => [
                'tax_report.create' => 'Buat Laporan Pajak',
                'tax_report.edit' => 'Ubah Laporan Pajak',
                'tax_report.delete' => 'Hapus Laporan Pajak',
            ],
        ],
        'coretax_export' => [
            'display_name' => 'Ekspor Coretax',
            'children' => [
                'coretax_export.create' => 'Buat Ekspor Coretax',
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

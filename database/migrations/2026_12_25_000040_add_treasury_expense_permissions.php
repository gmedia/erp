<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Izin granular Treasury (T3B-PR1, #1036):
 * - `expense_category` (+ create/edit/delete)                          : master kategori beban.
 * - `petty_cash` (+ create/edit/delete/approve/post/cancel)            : dana kas kecil & transaksinya.
 * - `cash_advance` (+ create/edit/delete/approve/disburse/settle/cancel): uang muka karyawan (fase berikutnya).
 * - `expense_claim` (+ create/edit/delete/approve/post/pay/cancel)     : klaim beban (fase berikutnya).
 * - `cash_flow_forecast_report`                                        : laporan proyeksi arus kas (leaf).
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
        'expense_category' => [
            'display_name' => 'Kategori Beban',
            'children' => [
                'expense_category.create' => 'Buat Kategori Beban',
                'expense_category.edit' => 'Ubah Kategori Beban',
                'expense_category.delete' => 'Hapus Kategori Beban',
            ],
        ],
        'petty_cash' => [
            'display_name' => 'Kas Kecil',
            'children' => [
                'petty_cash.create' => 'Buat Kas Kecil',
                'petty_cash.edit' => 'Ubah Kas Kecil',
                'petty_cash.delete' => 'Hapus Kas Kecil',
                'petty_cash.approve' => 'Setujui Kas Kecil',
                'petty_cash.post' => 'Posting Kas Kecil',
                'petty_cash.cancel' => 'Batalkan Kas Kecil',
            ],
        ],
        'cash_advance' => [
            'display_name' => 'Uang Muka Karyawan',
            'children' => [
                'cash_advance.create' => 'Buat Uang Muka',
                'cash_advance.edit' => 'Ubah Uang Muka',
                'cash_advance.delete' => 'Hapus Uang Muka',
                'cash_advance.approve' => 'Setujui Uang Muka',
                'cash_advance.disburse' => 'Cairkan Uang Muka',
                'cash_advance.settle' => 'Selesaikan Uang Muka',
                'cash_advance.cancel' => 'Batalkan Uang Muka',
            ],
        ],
        'expense_claim' => [
            'display_name' => 'Klaim Beban',
            'children' => [
                'expense_claim.create' => 'Buat Klaim Beban',
                'expense_claim.edit' => 'Ubah Klaim Beban',
                'expense_claim.delete' => 'Hapus Klaim Beban',
                'expense_claim.approve' => 'Setujui Klaim Beban',
                'expense_claim.post' => 'Posting Klaim Beban',
                'expense_claim.pay' => 'Bayar Klaim Beban',
                'expense_claim.cancel' => 'Batalkan Klaim Beban',
            ],
        ],
        'cash_flow_forecast_report' => [
            'display_name' => 'Laporan Proyeksi Arus Kas',
            'children' => [],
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

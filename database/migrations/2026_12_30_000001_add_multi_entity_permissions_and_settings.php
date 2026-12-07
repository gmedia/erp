<?php

use App\Models\Permission;
use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * Fondasi multi-entitas (T4D-PR1, #1069):
 *
 * 1. Izin granular `company`, `intercompany_transaction`, `consolidation_report`, dan
 *    `view_all_companies` (leaf lintas-perusahaan). Idempoten; tidak diberikan otomatis ke siapa pun.
 * 2. Enam setting GL konsolidasi (grup `accounting`, nilai null) agar tampil di Admin Settings.
 *    Pengisian dari COA dilakukan CoaSeeder::ensureConsolidationAccounts() dan hanya bila kosong.
 */
return new class extends Migration
{
    /**
     * Parent => anak. Dipakai juga oleh down() agar penghapusan eksplisit per parent.
     *
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'company' => [
            'display_name' => 'Perusahaan',
            'children' => [
                'company.create' => 'Buat Perusahaan',
                'company.edit' => 'Ubah Perusahaan',
                'company.delete' => 'Hapus Perusahaan',
            ],
        ],
        'view_all_companies' => [
            'display_name' => 'Lihat Semua Perusahaan (Admin Lintas Perusahaan)',
            'children' => [],
        ],
        'intercompany_transaction' => [
            'display_name' => 'Transaksi Antar Perusahaan',
            'children' => [
                'intercompany_transaction.create' => 'Buat Transaksi Antar Perusahaan',
                'intercompany_transaction.edit' => 'Ubah Transaksi Antar Perusahaan',
                'intercompany_transaction.delete' => 'Hapus Transaksi Antar Perusahaan',
                'intercompany_transaction.approve' => 'Setujui Transaksi Antar Perusahaan',
                'intercompany_transaction.post' => 'Posting Transaksi Antar Perusahaan',
                'intercompany_transaction.reverse' => 'Balik Transaksi Antar Perusahaan',
            ],
        ],
        'consolidation_report' => [
            'display_name' => 'Laporan Konsolidasi',
            'children' => [
                'consolidation_report.run' => 'Jalankan Laporan Konsolidasi',
            ],
        ],
    ];

    /**
     * @var list<string>
     */
    private const SETTING_KEYS = [
        'intercompany_receivable_account_id',
        'intercompany_payable_account_id',
        'intercompany_revenue_account_id',
        'intercompany_expense_account_id',
        'translation_reserve_account_id',
        'non_controlling_interest_account_id',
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

        foreach (self::SETTING_KEYS as $settingKey) {
            Setting::query()->firstOrCreate(
                ['key' => $settingKey],
                ['group' => 'accounting', 'value' => null, 'type' => 'string'],
            );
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
        // Setting dibiarkan: mapping ini bisa sudah diubah admin dan tidak aman dihapus otomatis.
    }
};

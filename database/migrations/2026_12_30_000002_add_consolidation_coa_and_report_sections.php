<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Akun konsolidasi & section laporan (T4D-PR1, #1069).
 *
 * Akun COA (`11900`, `21900`, `33000`, `34000`, `41950`, `51950`) dibuat oleh
 * CoaSeeder::ensureConsolidationAccounts(). Migrasi ini menangani instalasi yang sudah berjalan:
 *
 * 1. Mengisi enam setting GL konsolidasi yang masih kosong bila akun COA 2026 Enhanced sudah ada.
 *    Mapping admin tidak ditimpa.
 * 2. Merge idempoten JSON `report_sections.account_codes`: `41950` ke `operating_revenue` dan
 *    `51950` ke `cost_of_goods_sold` (konvensi seeder: seri 51xxx = HPP). Kustomisasi pengguna tidak ditimpa.
 * 3. Menyisipkan section `translation_reserve` (33000, sort 132) dan `non_controlling_interest`
 *    (34000, sort 134) pada `balance_sheet` tanpa mengubah `sort_order` section yang ada.
 *
 * Langsung memakai query builder (BUKAN ReportConfigurationSeeder::syncForUpgrade()) karena jalur
 * upgrade seeder tidak mengubah section yang sudah ada. Instalasi baru (belum ada konfigurasi
 * laporan) dilewati dan diisi lewat db:seed.
 */
return new class extends Migration
{
    /**
     * @var array<string, string> setting key => kode akun
     */
    private const SETTING_TO_CODE = [
        'intercompany_receivable_account_id' => '11900',
        'intercompany_payable_account_id' => '21900',
        'translation_reserve_account_id' => '33000',
        'non_controlling_interest_account_id' => '34000',
        'intercompany_revenue_account_id' => '41950',
        'intercompany_expense_account_id' => '51950',
    ];

    /**
     * [kode section, report_type, kode akun yang ditambahkan]
     *
     * @var list<array{0: string, 1: string, 2: string}>
     */
    private const CODE_MERGES = [
        ['operating_revenue', 'income_statement', '41950'],
        ['cost_of_goods_sold', 'income_statement', '51950'],
    ];

    /**
     * [kode section, nama, sort_order, kode akun]
     *
     * @var list<array{0: string, 1: string, 2: int, 3: string}>
     */
    private const NEW_BALANCE_SHEET_SECTIONS = [
        ['translation_reserve', 'Selisih Kurs Penjabaran (CTA)', 132, '33000'],
        ['non_controlling_interest', 'Kepentingan Non-Pengendali', 134, '34000'],
    ];

    public function up(): void
    {
        foreach (array_keys(self::SETTING_TO_CODE) as $settingKey) {
            Setting::query()->firstOrCreate(
                ['key' => $settingKey],
                ['group' => 'accounting', 'value' => null, 'type' => 'string'],
            );
        }

        $coaVersionId = DB::table('coa_versions')->where('name', 'COA 2026 Enhanced')->value('id');

        if ($coaVersionId !== null) {
            $this->linkAccountSettings((int) $coaVersionId);
        }

        foreach (self::CODE_MERGES as [$sectionCode, $reportType, $accountCode]) {
            $this->mergeAccountCode($reportType, $sectionCode, $accountCode);
        }

        foreach (self::NEW_BALANCE_SHEET_SECTIONS as [$code, $name, $sortOrder, $accountCode]) {
            $this->insertBalanceSheetSection($code, $name, $sortOrder, $accountCode);
        }
    }

    public function down(): void
    {
        // Setting dan kode akun pada report_sections dibiarkan agar kustomisasi pengguna tidak hilang.
    }

    private function linkAccountSettings(int $coaVersionId): void
    {
        foreach (self::SETTING_TO_CODE as $settingKey => $code) {
            $accountId = DB::table('accounts')
                ->where('coa_version_id', $coaVersionId)
                ->where('code', $code)
                ->value('id');

            if ($accountId === null) {
                continue;
            }

            $current = Setting::query()->where('key', $settingKey)->value('value');

            if ($current === null || trim((string) $current) === '') {
                Setting::query()->updateOrCreate(
                    ['key' => $settingKey],
                    ['group' => 'accounting', 'value' => (string) $accountId, 'type' => 'string'],
                );
            }
        }
    }

    private function mergeAccountCode(string $reportType, string $sectionCode, string $accountCode): void
    {
        $rows = DB::table('report_sections as rs')
            ->join('report_configurations as rc', 'rc.id', '=', 'rs.report_configuration_id')
            ->where('rc.report_type', $reportType)
            ->where('rs.code', $sectionCode)
            ->get(['rs.id', 'rs.account_codes']);

        foreach ($rows as $row) {
            if ($row->account_codes === null) {
                continue;
            }

            $codes = json_decode((string) $row->account_codes, true);

            if (! is_array($codes)) {
                continue;
            }

            $merged = array_values(array_unique([...$codes, $accountCode]));

            if ($merged === array_values($codes)) {
                continue;
            }

            DB::table('report_sections')
                ->where('id', $row->id)
                ->update(['account_codes' => json_encode($merged, JSON_THROW_ON_ERROR)]);
        }
    }

    private function insertBalanceSheetSection(string $code, string $name, int $sortOrder, string $accountCode): void
    {
        $configIds = DB::table('report_configurations')
            ->where('report_type', 'balance_sheet')
            ->pluck('id');

        foreach ($configIds as $configId) {
            $exists = DB::table('report_sections')
                ->where('report_configuration_id', $configId)
                ->where('code', $code)
                ->exists();

            if ($exists) {
                continue;
            }

            DB::table('report_sections')->insert([
                'report_configuration_id' => $configId,
                'parent_id' => null,
                'code' => $code,
                'name' => $name,
                'sort_order' => $sortOrder,
                'section_type' => 'detail',
                'account_type_filter' => 'equity',
                'account_sub_type_filter' => null,
                'account_codes' => json_encode([$accountCode], JSON_THROW_ON_ERROR),
                'sign_convention' => 'normal',
                'formula' => null,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
};

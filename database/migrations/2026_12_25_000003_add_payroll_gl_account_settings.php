<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Akun GL payroll (T3A-PR1, #1035).
 *
 * 1. Selalu membuat kedelapan setting `payroll_*_account_id` (nilai null) agar tampil di Admin Settings.
 * 2. Mengisi setting yang masih kosong bila akun COA 2026 Enhanced sudah ada. Mapping admin tidak ditimpa.
 * 3. Menambahkan kode beban payroll ke baris `operating_expense` pada `income_statement` yang sudah ada,
 *    tanpa menghapus kode kustomisasi pengguna.
 *
 * Idempoten. Akun itu sendiri dibuat oleh CoaSeeder::ensurePayrollAccounts().
 */
return new class extends Migration
{
    /**
     * @var array<string, string> setting key => kode akun
     */
    private const SETTING_TO_CODE = [
        'payroll_payable_account_id' => '21210',
        'payroll_pph21_payable_account_id' => '21220',
        'payroll_bpjs_kesehatan_payable_account_id' => '21230',
        'payroll_bpjs_ketenagakerjaan_payable_account_id' => '21240',
        'payroll_salary_expense_account_id' => '52100',
        'payroll_allowance_expense_account_id' => '52110',
        'payroll_bpjs_employer_expense_account_id' => '52120',
        'payroll_thr_expense_account_id' => '52130',
    ];

    /**
     * Kode beban payroll yang harus ikut dalam Laporan Laba Rugi (baris operating_expense).
     *
     * @var array<int, string>
     */
    private const PAYROLL_EXPENSE_CODES = ['52100', '52110', '52120', '52130'];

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

        $this->extendIncomeStatementOperatingExpense();
    }

    public function down(): void
    {
        // Setting dibiarkan: mapping ini bisa sudah diubah admin dan tidak aman dihapus otomatis.
        // Kode payroll pada report_sections juga dibiarkan agar kustomisasi pengguna tidak hilang.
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

    private function extendIncomeStatementOperatingExpense(): void
    {
        $rows = DB::table('report_sections as rs')
            ->join('report_configurations as rc', 'rc.id', '=', 'rs.report_configuration_id')
            ->where('rc.report_type', 'income_statement')
            ->where('rs.code', 'operating_expense')
            ->get(['rs.id', 'rs.account_codes']);

        foreach ($rows as $row) {
            if ($row->account_codes === null) {
                continue;
            }

            $codes = json_decode((string) $row->account_codes, true);

            if (! is_array($codes)) {
                continue;
            }

            $merged = array_values(array_unique([...$codes, ...self::PAYROLL_EXPENSE_CODES]));

            if ($merged === array_values($codes)) {
                continue;
            }

            DB::table('report_sections')
                ->where('id', $row->id)
                ->update(['account_codes' => json_encode($merged, JSON_THROW_ON_ERROR)]);
        }
    }
};

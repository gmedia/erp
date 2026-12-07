<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Akun GL payroll (T3A-PR1, #1035).
 *
 * Mengisi setting `payroll_*_account_id` untuk COA 2026 yang sudah ada. Akun itu sendiri
 * dibuat oleh CoaSeeder::ensurePayrollAccounts(); migrasi ini hanya menautkan setting bila
 * akunnya sudah ada dan setting masih kosong. Idempoten, dan tidak menimpa mapping admin.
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

    public function up(): void
    {
        $coaVersionId = DB::table('coa_versions')->where('name', 'COA 2026 Enhanced')->value('id');

        if ($coaVersionId === null) {
            return;
        }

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

    public function down(): void
    {
        // Setting dibiarkan: mapping ini bisa sudah diubah admin dan tidak aman dihapus otomatis.
    }
};

<?php

use App\Models\Account;
use App\Models\CoaVersion;
use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Akun COA proyek (T4C-PR1, #1073), idempoten per COA version:
 *
 * - 11410 Unbilled Project Revenue (aset lancar, debit; contract asset PSAK 72) di bawah 11000.
 * - 41300 Project Services Revenue (pendapatan, kredit) di bawah 40000.
 * - 51300 Direct Project Costs (beban, debit) di bawah 50000.
 *
 * Akun TIDAK dipasang di bawah akun leaf (41000/51000/52000). Setting `project_*` hanya diisi bila kosong,
 * dari COA 2026 Enhanced. Section laporan laba rugi digabung langsung (JSON-array merge) tanpa
 * menimpa kustomisasi pengguna.
 */
return new class extends Migration
{
    private const TARGET_COA_NAME = 'COA 2026 Enhanced';

    /** @var array<string, string> setting key => kode akun */
    private const SETTING_TO_CODE = [
        'project_unbilled_revenue_account_id' => '11410',
        'project_revenue_account_id' => '41300',
        'project_direct_cost_account_id' => '51300',
        'project_labor_absorption_account_id' => '52100',
    ];

    /** @var array<string, string> kode section => kode akun yang ditambahkan */
    private const SECTION_CODES = [
        'operating_revenue' => '41300',
        'cost_of_goods_sold' => '51300',
    ];

    public function up(): void
    {
        foreach (array_keys(self::SETTING_TO_CODE) as $key) {
            Setting::query()->firstOrCreate(
                ['key' => $key],
                ['group' => 'accounting', 'value' => null, 'type' => 'string'],
            );
        }

        CoaVersion::query()->each(function (CoaVersion $coaVersion): void {
            $this->ensureAccount($coaVersion, '11000', [
                'code' => '11410',
                'name' => 'Unbilled Project Revenue',
                'type' => 'asset',
                'sub_type' => 'current_asset',
                'normal_balance' => 'debit',
                'level' => 3,
                'is_cash_flow' => false,
            ]);

            $this->ensureAccount($coaVersion, '40000', [
                'code' => '41300',
                'name' => 'Project Services Revenue',
                'type' => 'revenue',
                'normal_balance' => 'credit',
                'level' => 2,
                'is_cash_flow' => false,
            ]);

            $this->ensureAccount($coaVersion, '50000', [
                'code' => '51300',
                'name' => 'Direct Project Costs',
                'type' => 'expense',
                'normal_balance' => 'debit',
                'level' => 2,
                'is_cash_flow' => false,
            ]);
        });

        $this->backfillSettings();
        $this->mergeIncomeStatementSections();
    }

    public function down(): void
    {
        // Akun, setting, dan kode section dibiarkan: bisa sudah dipakai jurnal atau diubah admin.
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function ensureAccount(CoaVersion $coaVersion, string $parentCode, array $attributes): void
    {
        $exists = Account::query()
            ->where('coa_version_id', $coaVersion->id)
            ->where('code', $attributes['code'])
            ->exists();

        if ($exists) {
            return;
        }

        $parent = Account::query()
            ->where('coa_version_id', $coaVersion->id)
            ->where('code', $parentCode)
            ->first();

        if ($parent === null) {
            return;
        }

        Account::query()->create([
            ...$attributes,
            'coa_version_id' => $coaVersion->id,
            'parent_id' => $parent->id,
            'is_active' => true,
        ]);
    }

    private function backfillSettings(): void
    {
        // Backfill KHUSUS dari COA 2026 Enhanced. Fallback ke versi COA aktif hanya bila nama itu tidak ada (mis. di-rename).
        $coaVersionId = DB::table('coa_versions')->where('name', self::TARGET_COA_NAME)->value('id');

        if ($coaVersionId === null) {
            $coaVersionId = DB::table('coa_versions')->where('status', 'active')->orderBy('id')->value('id');
        }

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

    private function mergeIncomeStatementSections(): void
    {
        foreach (self::SECTION_CODES as $sectionCode => $accountCode) {
            $rows = DB::table('report_sections as rs')
                ->join('report_configurations as rc', 'rc.id', '=', 'rs.report_configuration_id')
                ->where('rc.report_type', 'income_statement')
                ->where('rs.code', $sectionCode)
                ->get(['rs.id', 'rs.account_codes']);

            foreach ($rows as $row) {
                if ($row->account_codes === null) {
                    continue;
                }

                $codes = json_decode((string) $row->account_codes, true);

                if (! is_array($codes) || in_array($accountCode, $codes, true)) {
                    continue;
                }

                DB::table('report_sections')
                    ->where('id', $row->id)
                    ->update(['account_codes' => json_encode([...array_values($codes), $accountCode], JSON_THROW_ON_ERROR)]);
            }
        }
    }
};

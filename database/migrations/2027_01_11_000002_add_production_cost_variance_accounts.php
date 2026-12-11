<?php

use App\Support\Database\PublicUlidColumn;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rincian varians biaya produksi (Track 6B, T6B-PR7, #1345) pada instalasi yang sudah ada:
 *
 * 1. Membuat grup "Production Cost Variance Breakdown" (51400) di bawah grup beban (50000) — BUKAN di
 *    bawah daun aktif 51000/52000 — lalu daun material/labor/overhead varians (51410/51420/51430) di
 *    bawah grup 51400. Seluruh langkah idempoten dan dilewati bila versi COA tidak ada (COA kustom).
 *    CoaSeeder::ensureProductionCostVarianceAccounts() melakukan hal yang sama untuk instalasi baru.
 * 2. Menautkan setting `manufacturing_*_cost_variance_account_id` HANYA bila masih kosong.
 */
return new class extends Migration
{
    private const COA_VERSION_NAME = 'COA 2026 Enhanced';

    /**
     * @var list<array{code: string, parent: string, name: string, level: int}>
     */
    private const ACCOUNTS = [
        ['code' => '51400', 'parent' => '50000', 'name' => 'Production Cost Variance Breakdown', 'level' => 2],
        ['code' => '51410', 'parent' => '51400', 'name' => 'Material Cost Variance', 'level' => 3],
        ['code' => '51420', 'parent' => '51400', 'name' => 'Labor Cost Variance', 'level' => 3],
        ['code' => '51430', 'parent' => '51400', 'name' => 'Overhead Cost Variance', 'level' => 3],
    ];

    /**
     * @var array<string, string> setting key => account code
     */
    private const SETTINGS = [
        'manufacturing_material_cost_variance_account_id' => '51410',
        'manufacturing_labor_cost_variance_account_id' => '51420',
        'manufacturing_overhead_cost_variance_account_id' => '51430',
    ];

    public function up(): void
    {
        $coaVersionId = $this->coaVersionId();

        if ($coaVersionId === null) {
            return;
        }

        foreach (self::ACCOUNTS as $definition) {
            $this->ensureAccount($coaVersionId, $definition);
        }

        foreach (self::SETTINGS as $settingKey => $code) {
            $accountId = DB::table('accounts')
                ->where('coa_version_id', $coaVersionId)
                ->where('code', $code)
                ->value('id');

            if ($accountId !== null) {
                $this->linkSettingIfBlank($settingKey, (int) $accountId);
            }
        }
    }

    public function down(): void
    {
        $coaVersionId = $this->coaVersionId();

        if ($coaVersionId === null) {
            return;
        }

        // Daun lebih dulu, lalu grup induknya.
        foreach (array_reverse(self::ACCOUNTS) as $definition) {
            $accountId = DB::table('accounts')
                ->where('coa_version_id', $coaVersionId)
                ->where('code', $definition['code'])
                ->value('id');

            if ($accountId === null) {
                continue;
            }

            foreach (self::SETTINGS as $settingKey => $code) {
                if ($code !== $definition['code']) {
                    continue;
                }

                DB::table('settings')
                    ->where('key', $settingKey)
                    ->where('value', (string) $accountId)
                    ->update(['value' => null, 'updated_at' => now()]);
            }

            $inUse = DB::table('journal_entry_lines')->where('account_id', $accountId)->exists()
                || DB::table('accounts')->where('parent_id', $accountId)->exists();

            if (! $inUse) {
                DB::table('accounts')->where('id', $accountId)->delete();
            }
        }
    }

    private function coaVersionId(): ?int
    {
        $id = DB::table('coa_versions')->where('name', self::COA_VERSION_NAME)->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * @param  array{code: string, parent: string, name: string, level: int}  $definition
     */
    private function ensureAccount(int $coaVersionId, array $definition): void
    {
        $exists = DB::table('accounts')
            ->where('coa_version_id', $coaVersionId)
            ->where('code', $definition['code'])
            ->exists();

        if ($exists) {
            return;
        }

        $parentId = DB::table('accounts')
            ->where('coa_version_id', $coaVersionId)
            ->where('code', $definition['parent'])
            ->value('id');

        if ($parentId === null) {
            return;
        }

        DB::table('accounts')->insert([
            // Kolom ulid ditambah migrasi 2026_12_31_000015; ada saat up() dijalankan ulang.
            ...(Schema::hasColumn('accounts', 'ulid') ? ['ulid' => PublicUlidColumn::generate()] : []),
            'code' => $definition['code'],
            'name' => $definition['name'],
            'type' => 'expense',
            'sub_type' => null,
            'normal_balance' => 'debit',
            'level' => $definition['level'],
            'is_active' => true,
            'is_cash_flow' => false,
            'coa_version_id' => $coaVersionId,
            'parent_id' => $parentId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function linkSettingIfBlank(string $settingKey, int $accountId): void
    {
        $setting = DB::table('settings')->where('key', $settingKey)->first();

        if ($setting === null) {
            DB::table('settings')->insert([
                'group' => 'accounting',
                'key' => $settingKey,
                'value' => (string) $accountId,
                'type' => 'string',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return;
        }

        if ($setting->value !== null && trim((string) $setting->value) !== '') {
            return;
        }

        DB::table('settings')
            ->where('key', $settingKey)
            ->update(['value' => (string) $accountId, 'updated_at' => now()]);
    }
};

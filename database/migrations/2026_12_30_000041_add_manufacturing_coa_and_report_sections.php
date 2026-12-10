<?php

use App\Support\Database\PublicUlidColumn;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Akun Manufaktur (T4B-PR1, #1071) pada instalasi yang sudah ada:
 *
 * 1. Membuat akun 11320 (WIP, di bawah 11000), 51100 (Overhead Dibebankan) dan 51200 (Selisih Biaya
 *    Produksi) (keduanya di bawah grup beban 50000, BUKAN di bawah daun 51000/52000) pada COA
 *    "COA 2026 Enhanced" secara idempoten. Akun dilewati bila parent tidak ada (COA kustom); seluruh
 *    langkah dilewati bila versi COA tidak ada. CoaSeeder::ensureManufacturingAccounts() melakukan hal
 *    yang sama untuk instalasi baru.
 * 2. Menautkan setting `manufacturing_*_account_id` HANYA bila masih kosong (nilai admin dipertahankan).
 * 3. Merge array JSON `report_sections.account_codes` section HPP (`cost_of_goods_sold`): hanya
 *    menambah kode yang belum ada; section dengan `account_codes` null tidak diubah. Sengaja TIDAK
 *    memanggil ReportConfigurationSeeder::syncForUpgrade() karena no-op pada DB existing.
 */
return new class extends Migration
{
    private const CODES = ['51100', '51200'];

    private const COA_VERSION_NAME = 'COA 2026 Enhanced';

    /**
     * @var array<string, array{parent: string, attributes: array<string, mixed>}> setting key => definisi akun
     */
    private const ACCOUNTS = [
        'manufacturing_wip_account_id' => [
            'parent' => '11000',
            'attributes' => ['code' => '11320', 'name' => 'Work in Process Inventory', 'type' => 'asset', 'sub_type' => 'current_asset', 'normal_balance' => 'debit', 'level' => 3],
        ],
        'manufacturing_overhead_applied_account_id' => [
            'parent' => '50000',
            'attributes' => ['code' => '51100', 'name' => 'Manufacturing Overhead Applied', 'type' => 'expense', 'sub_type' => null, 'normal_balance' => 'debit', 'level' => 2],
        ],
        'manufacturing_variance_account_id' => [
            'parent' => '50000',
            'attributes' => ['code' => '51200', 'name' => 'Production Cost Variance', 'type' => 'expense', 'sub_type' => null, 'normal_balance' => 'debit', 'level' => 2],
        ],
    ];

    public function up(): void
    {
        $this->ensureAccountsAndSettings();

        foreach ($this->cogsSections() as $section) {
            $current = $this->decodeCodes($section->account_codes);

            if ($current === null) {
                continue;
            }

            $merged = array_values(array_unique([...$current, ...self::CODES]));

            if ($merged === $current) {
                continue;
            }

            DB::table('report_sections')
                ->where('id', $section->id)
                ->update(['account_codes' => json_encode($merged)]);
        }
    }

    public function down(): void
    {
        $this->removeAccountsAndSettings();

        foreach ($this->cogsSections() as $section) {
            $current = $this->decodeCodes($section->account_codes);

            if ($current === null) {
                continue;
            }

            $remaining = array_values(array_diff($current, self::CODES));

            if ($remaining === $current) {
                continue;
            }

            DB::table('report_sections')
                ->where('id', $section->id)
                ->update(['account_codes' => json_encode($remaining)]);
        }
    }

    private function coaVersionId(): ?int
    {
        $id = DB::table('coa_versions')->where('name', self::COA_VERSION_NAME)->value('id');

        return $id === null ? null : (int) $id;
    }

    private function ensureAccountsAndSettings(): void
    {
        $coaVersionId = $this->coaVersionId();

        if ($coaVersionId === null) {
            return;
        }

        foreach (self::ACCOUNTS as $settingKey => $definition) {
            $code = $definition['attributes']['code'];

            $accountId = DB::table('accounts')
                ->where('coa_version_id', $coaVersionId)
                ->where('code', $code)
                ->value('id');

            if ($accountId === null) {
                $parentId = DB::table('accounts')
                    ->where('coa_version_id', $coaVersionId)
                    ->where('code', $definition['parent'])
                    ->value('id');

                if ($parentId === null) {
                    continue;
                }

                $accountId = DB::table('accounts')->insertGetId([
                    // Kolom ulid ditambah migrasi 2026_12_31_000015; ada saat up() dijalankan ulang.
                    ...(Schema::hasColumn('accounts', 'ulid') ? ['ulid' => PublicUlidColumn::generate()] : []),
                    ...$definition['attributes'],
                    'coa_version_id' => $coaVersionId,
                    'parent_id' => $parentId,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $this->linkSettingIfBlank($settingKey, (int) $accountId);
        }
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

    private function removeAccountsAndSettings(): void
    {
        $coaVersionId = $this->coaVersionId();

        if ($coaVersionId === null) {
            return;
        }

        foreach (self::ACCOUNTS as $settingKey => $definition) {
            $accountId = DB::table('accounts')
                ->where('coa_version_id', $coaVersionId)
                ->where('code', $definition['attributes']['code'])
                ->value('id');

            if ($accountId === null) {
                continue;
            }

            DB::table('settings')
                ->where('key', $settingKey)
                ->where('value', (string) $accountId)
                ->update(['value' => null, 'updated_at' => now()]);

            $inUse = DB::table('journal_entry_lines')->where('account_id', $accountId)->exists()
                || DB::table('accounts')->where('parent_id', $accountId)->exists();

            if (! $inUse) {
                DB::table('accounts')->where('id', $accountId)->delete();
            }
        }
    }

    /**
     * @return Collection<int, object>
     */
    private function cogsSections()
    {
        return DB::table('report_sections')
            ->join('report_configurations', 'report_configurations.id', '=', 'report_sections.report_configuration_id')
            ->where('report_configurations.code', 'income_statement')
            ->where('report_sections.code', 'cost_of_goods_sold')
            ->select('report_sections.id', 'report_sections.account_codes')
            ->get();
    }

    /**
     * @return list<string>|null null bila kolom kosong atau bukan array JSON.
     */
    private function decodeCodes(mixed $raw): ?array
    {
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return null;
        }

        return array_values(array_map('strval', $decoded));
    }
};

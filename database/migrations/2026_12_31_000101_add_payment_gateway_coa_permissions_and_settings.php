<?php

use App\Models\Permission;
use App\Models\Setting;
use App\Support\Database\PublicUlidColumn;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Izin, setting GL, dan akun Payment Gateway (T5B-PG-PR1, #1195) pada instalasi yang sudah ada:
 *
 * 1. Izin granular konfigurasi gateway (`Permission::updateOrCreate`), tidak diberikan otomatis.
 * 2. Setting `payment_gateway_*_account_id` dibuat kosong bila belum ada (nilai admin dipertahankan).
 * 3. Akun 11130 (kliring, di bawah 11000) dan 52210 (beban biaya merchant, di bawah grup 50000 — BUKAN
 *    daun 52000) pada "COA 2026 Enhanced"; setting hanya ditautkan bila masih kosong.
 * 4. Merge `report_sections.account_codes` section `operating_expense` dengan 52210 (hanya menambah;
 *    section ber-`account_codes` null tidak diubah). Sengaja tidak memanggil syncForUpgrade() karena
 *    no-op pada DB existing.
 *
 * Idempoten.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'payment_gateway_config' => [
            'display_name' => 'Konfigurasi Payment Gateway',
            'children' => [
                'payment_gateway_config.create' => 'Buat Konfigurasi Payment Gateway',
                'payment_gateway_config.edit' => 'Ubah Konfigurasi Payment Gateway',
                'payment_gateway_config.delete' => 'Hapus Konfigurasi Payment Gateway',
            ],
        ],
    ];

    private const COA_VERSION_NAME = 'COA 2026 Enhanced';

    private const EXPENSE_CODE = '52210';

    /**
     * @var array<string, array{parent: string, attributes: array<string, mixed>}> setting key => definisi akun
     */
    private const ACCOUNTS = [
        'payment_gateway_clearing_account_id' => [
            'parent' => '11000',
            'attributes' => ['code' => '11130', 'name' => 'Payment Gateway Clearing', 'type' => 'asset', 'sub_type' => 'current_asset', 'normal_balance' => 'debit', 'level' => 3, 'is_cash_flow' => true],
        ],
        'payment_gateway_fee_expense_account_id' => [
            'parent' => '50000',
            'attributes' => ['code' => '52210', 'name' => 'Payment Gateway & Merchant Fee Expense', 'type' => 'expense', 'sub_type' => null, 'normal_balance' => 'debit', 'level' => 2, 'is_cash_flow' => false],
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

        foreach (array_keys(self::ACCOUNTS) as $key) {
            Setting::query()->firstOrCreate(
                ['key' => $key],
                ['group' => 'accounting', 'value' => null, 'type' => 'string'],
            );
        }

        $this->ensureAccountsAndSettings();

        foreach ($this->operatingExpenseSections() as $section) {
            $current = $this->decodeCodes($section->account_codes);

            if ($current === null) {
                continue;
            }

            $merged = array_values(array_unique([...$current, self::EXPENSE_CODE]));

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

        foreach ($this->operatingExpenseSections() as $section) {
            $current = $this->decodeCodes($section->account_codes);

            if ($current === null) {
                continue;
            }

            $remaining = array_values(array_diff($current, [self::EXPENSE_CODE]));

            if ($remaining === $current) {
                continue;
            }

            DB::table('report_sections')
                ->where('id', $section->id)
                ->update(['account_codes' => json_encode($remaining)]);
        }

        Setting::query()->whereIn('key', array_keys(self::ACCOUNTS))->delete();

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
            $accountId = DB::table('accounts')
                ->where('coa_version_id', $coaVersionId)
                ->where('code', $definition['attributes']['code'])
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
                    'ulid' => PublicUlidColumn::generate(),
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
                || DB::table('accounts')->where('parent_id', $accountId)->exists()
                || (Schema::hasTable('payment_gateway_configs')
                    && DB::table('payment_gateway_configs')
                        ->where(fn ($q) => $q->where('clearing_account_id', $accountId)
                            ->orWhere('settlement_bank_account_id', $accountId)
                            ->orWhere('fee_expense_account_id', $accountId))
                        ->exists());

            if (! $inUse) {
                DB::table('accounts')->where('id', $accountId)->delete();
            }
        }
    }

    /**
     * @return Collection<int, object>
     */
    private function operatingExpenseSections()
    {
        return DB::table('report_sections')
            ->join('report_configurations', 'report_configurations.id', '=', 'report_sections.report_configuration_id')
            ->where('report_configurations.code', 'income_statement')
            ->where('report_sections.code', 'operating_expense')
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

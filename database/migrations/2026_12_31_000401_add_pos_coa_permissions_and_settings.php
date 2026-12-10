<?php

use App\Models\Permission;
use App\Models\Setting;
use App\Support\Database\PublicUlidColumn;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Izin, setting GL, dan akun POS native (T6C-POS-PR1, #1244) pada instalasi yang sudah ada:
 *
 * 1. Grup izin `pos` beserta anak-anaknya (`Permission::updateOrCreate`), tidak diberikan otomatis.
 * 2. Setting `pos_*_account_id` dibuat kosong bila belum ada, dan `pos_shift_variance_approval_threshold`
 *    dibuat dengan default `50000.00` hanya bila belum ada (nilai admin dipertahankan).
 * 3. Akun 11140 (kas laci, di bawah 11000), 21160 (kliring selisih stok, di bawah 21000), 41850
 *    (selisih lebih kas, di bawah grup 40000 — BUKAN daun 41000), dan 52220 (selisih kurang kas, di bawah
 *    grup 50000 — BUKAN daun 52000) pada "COA 2026 Enhanced"; setting hanya ditautkan bila masih kosong.
 * 4. Merge `report_sections.account_codes` (hanya menambah; section ber-`account_codes` null tidak diubah).
 *
 * Idempoten.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'pos' => [
            'display_name' => 'POS Ritel',
            'children' => [
                'pos.operate' => 'Operasikan Kasir POS',
                'pos.terminal.view' => 'Lihat Terminal POS',
                'pos.terminal.manage' => 'Kelola Terminal POS',
                'pos.shift.view' => 'Lihat Shift POS',
                'pos.shift.approve_variance' => 'Setujui Selisih Kas Shift POS',
                'pos.order.view' => 'Lihat Pesanan POS',
                'pos.order.approve_void_refund' => 'Setujui Void & Refund Pesanan POS',
                'pos.stock_variance.view' => 'Lihat Selisih Stok POS',
                'pos.stock_variance.reconcile' => 'Rekonsiliasi Selisih Stok POS',
            ],
        ],
    ];

    private const COA_VERSION_NAME = 'COA 2026 Enhanced';

    private const VARIANCE_THRESHOLD_KEY = 'pos_shift_variance_approval_threshold';

    private const VARIANCE_THRESHOLD_DEFAULT = '50000.00';

    /**
     * @var array<string, array{parent: string, attributes: array<string, mixed>}> setting key => definisi akun
     */
    private const ACCOUNTS = [
        'pos_cash_register_default_account_id' => [
            'parent' => '11000',
            'attributes' => ['code' => '11140', 'name' => 'Cash on Hand - POS Register', 'type' => 'asset', 'sub_type' => 'current_asset', 'normal_balance' => 'debit', 'level' => 3, 'is_cash_flow' => true],
        ],
        'pos_inventory_shortage_clearing_account_id' => [
            'parent' => '21000',
            'attributes' => ['code' => '21160', 'name' => 'POS Inventory Shortage Clearing', 'type' => 'liability', 'sub_type' => 'current_liability', 'normal_balance' => 'credit', 'level' => 3, 'is_cash_flow' => false],
        ],
        'pos_cash_overage_account_id' => [
            'parent' => '40000',
            'attributes' => ['code' => '41850', 'name' => 'POS Cash Overage & Rounding Gain', 'type' => 'revenue', 'sub_type' => null, 'normal_balance' => 'credit', 'level' => 2, 'is_cash_flow' => false],
        ],
        'pos_cash_shortage_account_id' => [
            'parent' => '50000',
            'attributes' => ['code' => '52220', 'name' => 'POS Cash Shortage & Rounding Loss', 'type' => 'expense', 'sub_type' => null, 'normal_balance' => 'debit', 'level' => 2, 'is_cash_flow' => false],
        ],
    ];

    /**
     * @var array<string, string> kode section laporan laba rugi => kode akun yang ditambahkan
     */
    private const REPORT_SECTION_CODES = [
        'non_operating_revenue' => '41850',
        'non_operating_expense' => '52220',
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

        Setting::query()->firstOrCreate(
            ['key' => self::VARIANCE_THRESHOLD_KEY],
            ['group' => 'accounting', 'value' => self::VARIANCE_THRESHOLD_DEFAULT, 'type' => 'string'],
        );

        $this->ensureAccountsAndSettings();

        foreach (self::REPORT_SECTION_CODES as $sectionCode => $accountCode) {
            foreach ($this->incomeStatementSections($sectionCode) as $section) {
                $current = $this->decodeCodes($section->account_codes);

                if ($current === null) {
                    continue;
                }

                $merged = array_values(array_unique([...$current, $accountCode]));

                if ($merged === $current) {
                    continue;
                }

                DB::table('report_sections')
                    ->where('id', $section->id)
                    ->update(['account_codes' => json_encode($merged)]);
            }
        }
    }

    public function down(): void
    {
        $this->removeAccountsAndSettings();

        foreach (self::REPORT_SECTION_CODES as $sectionCode => $accountCode) {
            foreach ($this->incomeStatementSections($sectionCode) as $section) {
                $current = $this->decodeCodes($section->account_codes);

                if ($current === null) {
                    continue;
                }

                $remaining = array_values(array_diff($current, [$accountCode]));

                if ($remaining === $current) {
                    continue;
                }

                DB::table('report_sections')
                    ->where('id', $section->id)
                    ->update(['account_codes' => json_encode($remaining)]);
            }
        }

        Setting::query()->whereIn('key', [...array_keys(self::ACCOUNTS), self::VARIANCE_THRESHOLD_KEY])->delete();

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
                    ...$definition['attributes'],
                    ...(Schema::hasColumn('accounts', 'ulid') ? ['ulid' => PublicUlidColumn::generate()] : []),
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
                || (Schema::hasTable('pos_terminals')
                    && DB::table('pos_terminals')->where('cash_drawer_account_id', $accountId)->exists())
                || (Schema::hasTable('pos_cash_movements')
                    && DB::table('pos_cash_movements')->where('counter_account_id', $accountId)->exists());

            if (! $inUse) {
                DB::table('accounts')->where('id', $accountId)->delete();
            }
        }
    }

    /**
     * @return Collection<int, object>
     */
    private function incomeStatementSections(string $sectionCode)
    {
        return DB::table('report_sections')
            ->join('report_configurations', 'report_configurations.id', '=', 'report_sections.report_configuration_id')
            ->where('report_configurations.code', 'income_statement')
            ->where('report_sections.code', $sectionCode)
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

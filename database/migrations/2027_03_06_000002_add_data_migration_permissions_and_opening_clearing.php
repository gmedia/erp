<?php

use App\Models\Permission;
use App\Models\Setting;
use App\Support\Database\PublicUlidColumn;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fondasi Guided Cutover & Migration Engine (T7A-PR1, #1577) untuk instalasi existing:
 *
 * 1. Izin `data_migration` (+ create/commit/rollback), idempoten, tidak diberikan otomatis.
 * 2. Akun equity leaf `39900` (*Opening Balance Clearing*) di bawah grup `30000` pada setiap
 *    COA version yang memiliki parent tersebut (diselaraskan dengan CoaSeeder), lalu mengisi
 *    setting `migration_opening_clearing_account_id` hanya bila masih kosong.
 *
 * Idempoten.
 */
return new class extends Migration
{
    private const COA_VERSION_NAME = 'COA 2026 Enhanced';

    private const ACCOUNT_PARENT_CODE = '30000';

    private const ACCOUNT_CODE = '39900';

    private const ACCOUNT_NAME = 'Opening Balance Clearing';

    private const SETTING_KEY = 'migration_opening_clearing_account_id';

    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'data_migration' => [
            'display_name' => 'Migrasi Data',
            'children' => [
                'data_migration.create' => 'Buat Batch Migrasi Data',
                'data_migration.commit' => 'Commit Batch Migrasi Data',
                'data_migration.rollback' => 'Rollback Batch Migrasi Data',
            ],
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

        Setting::query()->firstOrCreate(
            ['key' => self::SETTING_KEY],
            ['group' => 'accounting', 'value' => null, 'type' => 'string'],
        );

        $this->ensureAccountsAndSetting();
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

        $this->removeAccountsAndSetting();
        Setting::query()->where('key', self::SETTING_KEY)->delete();
    }

    private function ensureAccountsAndSetting(): void
    {
        $coaVersionIds = DB::table('coa_versions')->orderBy('id')->pluck('id');

        foreach ($coaVersionIds as $coaVersionId) {
            $versionId = (int) $coaVersionId;

            $exists = DB::table('accounts')
                ->where('coa_version_id', $versionId)
                ->where('code', self::ACCOUNT_CODE)
                ->exists();

            if ($exists) {
                continue;
            }

            $parent = DB::table('accounts')
                ->where('coa_version_id', $versionId)
                ->where('code', self::ACCOUNT_PARENT_CODE)
                ->first(['id', 'level']);

            if ($parent === null) {
                continue;
            }

            DB::table('accounts')->insert([
                ...(Schema::hasColumn('accounts', 'ulid') ? ['ulid' => PublicUlidColumn::generate()] : []),
                'coa_version_id' => $versionId,
                'parent_id' => $parent->id,
                'code' => self::ACCOUNT_CODE,
                'name' => self::ACCOUNT_NAME,
                'type' => 'equity',
                'sub_type' => null,
                'normal_balance' => 'credit',
                'level' => ((int) $parent->level) + 1,
                'is_active' => true,
                'is_cash_flow' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $coaVersionId = $this->resolveSettingCoaVersionId();

        if ($coaVersionId === null) {
            return;
        }

        $accountId = DB::table('accounts')
            ->where('coa_version_id', $coaVersionId)
            ->where('code', self::ACCOUNT_CODE)
            ->value('id');

        if ($accountId === null) {
            return;
        }

        $current = Setting::query()->where('key', self::SETTING_KEY)->value('value');

        if ($current === null || trim((string) $current) === '') {
            Setting::query()->updateOrCreate(
                ['key' => self::SETTING_KEY],
                ['group' => 'accounting', 'value' => (string) $accountId, 'type' => 'string'],
            );
        }
    }

    private function resolveSettingCoaVersionId(): ?int
    {
        $preferred = DB::table('coa_versions')->where('name', self::COA_VERSION_NAME)->value('id');

        if ($preferred !== null) {
            return (int) $preferred;
        }

        $active = DB::table('coa_versions')
            ->where('status', 'active')
            ->orderBy('id')
            ->value('id');

        if ($active !== null) {
            return (int) $active;
        }

        $firstWithAccount = DB::table('accounts')
            ->where('code', self::ACCOUNT_CODE)
            ->orderBy('id')
            ->value('coa_version_id');

        return $firstWithAccount === null ? null : (int) $firstWithAccount;
    }

    private function removeAccountsAndSetting(): void
    {
        $accounts = DB::table('accounts')
            ->where('code', self::ACCOUNT_CODE)
            ->get(['id']);

        foreach ($accounts as $account) {
            $accountId = (int) $account->id;

            $inUse = DB::table('journal_entry_lines')->where('account_id', $accountId)->exists()
                || DB::table('accounts')->where('parent_id', $accountId)->exists();

            if (! $inUse) {
                DB::table('accounts')->where('id', $accountId)->delete();
            }
        }
    }
};

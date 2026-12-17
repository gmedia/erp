<?php

namespace App\Services\DataMigration;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\CoaVersion;
use App\Models\FiscalYear;
use App\Models\Setting;
use App\Services\DataMigration\Concerns\ReadsCutoverPayload;

/**
 * Resolusi akun cutover (39900 clearing + akun kontrol AR/AP/persediaan/aset tetap) per tanggal
 * cutover. Dipakai bersama oleh dry-run (T7A-PR3, #1589) dan commit (T7A-PR4, #1600) agar kedua
 * mesin selalu memilih akun yang sama untuk versi COA yang sama.
 */
final class CutoverAccountResolver
{
    use ReadsCutoverPayload;

    public const CLEARING_CODE = '39900';

    public const CLEARING_SETTING_KEY = 'migration_opening_clearing_account_id';

    public const ROLE_AR = 'ar';

    public const ROLE_AP = 'ap';

    public const ROLE_INVENTORY = 'inventory';

    public const ROLE_FIXED_ASSET_COST = 'fixed_asset_cost';

    public const ROLE_ACCUMULATED_DEPRECIATION = 'accumulated_depreciation';

    /**
     * @var array<string, string>
     */
    public const CONTROL_ACCOUNT_CODES = [
        self::ROLE_AR => '11200',
        self::ROLE_AP => '21100',
        self::ROLE_INVENTORY => '11300',
        self::ROLE_FIXED_ASSET_COST => '12100',
        self::ROLE_ACCUMULATED_DEPRECIATION => '12200',
    ];

    /**
     * @var array<string, list<string>>
     */
    private const CONTROL_SETTING_KEYS = [
        self::ROLE_AR => ['ar_control_account_id', 'migration_ar_control_account_id', 'default_ar_account_id'],
        self::ROLE_AP => ['ap_control_account_id', 'migration_ap_control_account_id', 'default_ap_account_id'],
        self::ROLE_INVENTORY => [
            'inventory_account_id',
            'migration_inventory_account_id',
            'default_inventory_account_id',
        ],
        self::ROLE_FIXED_ASSET_COST => [
            'fixed_asset_account_id',
            'migration_fixed_asset_account_id',
            'asset_cost_account_id',
        ],
        self::ROLE_ACCUMULATED_DEPRECIATION => [
            'accumulated_depreciation_account_id',
            'migration_accumulated_depreciation_account_id',
            'accumulated_depr_account_id',
        ],
    ];

    /**
     * @return array<string, mixed>
     */
    public function context(string $cutoverDate): array
    {
        $fiscalYear = FiscalYear::query()
            ->where('start_date', '<=', $cutoverDate)
            ->where('end_date', '>=', $cutoverDate)
            ->orderBy('start_date')
            ->orderBy('id')
            ->first();

        $coaVersion = null;

        if ($fiscalYear !== null) {
            $coaVersion = CoaVersion::query()
                ->where('fiscal_year_id', $fiscalYear->id)
                ->where('status', 'active')
                ->orderBy('id')
                ->first();
        }

        if ($coaVersion === null) {
            $coaVersion = CoaVersion::query()->where('status', 'active')->orderByDesc('id')->first();
        }

        if ($coaVersion === null) {
            $coaVersion = CoaVersion::query()->orderByDesc('id')->first();
        }

        $targetVersionId = $coaVersion !== null ? (int) $coaVersion->id : null;
        $clearing = $this->resolveClearingAccount($targetVersionId);
        $roles = [];
        $roleByAccountId = [];

        foreach (self::CONTROL_ACCOUNT_CODES as $role => $code) {
            $account = $this->resolveControlAccount($role, $code, $targetVersionId);
            $roles[$role] = $account;

            if ($account !== null) {
                $roleByAccountId[(int) $account->id] = $role;
            }
        }

        return [
            'coa_version_id' => $targetVersionId,
            'clearing' => $clearing,
            'roles' => $roles,
            'role_by_account_id' => $roleByAccountId,
        ];
    }

    public function accountByCode(string $code, ?int $targetVersionId): ?Account
    {
        if ($targetVersionId === null) {
            $candidates = Account::query()
                ->where('code', $code)
                ->where('is_active', true)
                ->whereDoesntHave('children')
                ->orderByDesc('coa_version_id')
                ->orderBy('id')
                ->get();

            return $candidates->first();
        }

        $exact = Account::query()
            ->where('coa_version_id', $targetVersionId)
            ->where('code', $code)
            ->where('is_active', true)
            ->whereDoesntHave('children')
            ->first();

        if ($exact !== null) {
            return $exact;
        }

        $sourceIds = Account::query()
            ->where('code', $code)
            ->where('is_active', true)
            ->pluck('id')
            ->all();

        if ($sourceIds === []) {
            return null;
        }

        return $this->singleMappedLeaf($sourceIds, $targetVersionId);
    }

    private function resolveClearingAccount(?int $targetVersionId): ?Account
    {
        $accountId = $this->positiveInt(Setting::get(self::CLEARING_SETTING_KEY));

        if ($accountId !== null) {
            $primary = Account::query()->find($accountId);

            if ($primary !== null) {
                $mapped = $this->mapAccountToVersion($primary, $targetVersionId);

                if ($mapped !== null) {
                    return $mapped;
                }
            }
        }

        $byCode = $this->accountByCode(self::CLEARING_CODE, $targetVersionId);

        if ($byCode !== null) {
            return $byCode;
        }

        return Account::query()
            ->where('code', self::CLEARING_CODE)
            ->where('is_active', true)
            ->whereDoesntHave('children')
            ->orderByDesc('coa_version_id')
            ->orderBy('id')
            ->first();
    }

    private function resolveControlAccount(string $role, string $code, ?int $targetVersionId): ?Account
    {
        foreach (self::CONTROL_SETTING_KEYS[$role] ?? [] as $settingKey) {
            $accountId = $this->positiveInt(Setting::get($settingKey));

            if ($accountId === null) {
                continue;
            }

            $primary = Account::query()->find($accountId);

            if ($primary === null) {
                continue;
            }

            $mapped = $this->mapAccountToVersion($primary, $targetVersionId);

            if ($mapped !== null) {
                return $mapped;
            }
        }

        return $this->accountByCode($code, $targetVersionId);
    }

    private function mapAccountToVersion(Account $primary, ?int $targetVersionId): ?Account
    {
        if ($targetVersionId === null) {
            if ($primary->is_active && ! $primary->children()->exists()) {
                return $primary;
            }

            return Account::query()
                ->where('code', $primary->code)
                ->where('is_active', true)
                ->whereDoesntHave('children')
                ->orderByDesc('coa_version_id')
                ->orderBy('id')
                ->first();
        }

        if ((int) $primary->coa_version_id === $targetVersionId
            && $primary->is_active
            && ! $primary->children()->exists()) {
            return $primary;
        }

        $sameCode = Account::query()
            ->where('coa_version_id', $targetVersionId)
            ->where('code', $primary->code)
            ->where('is_active', true)
            ->whereDoesntHave('children')
            ->first();

        if ($sameCode !== null) {
            return $sameCode;
        }

        return $this->singleMappedLeaf([(int) $primary->id], $targetVersionId);
    }

    /**
     * Akun daun aktif di versi COA target yang dipetakan (dua arah) dari salah satu akun sumber; hanya
     * diterima bila kandidatnya tepat satu (pemetaan ambigu dianggap tidak ada).
     *
     * @param  list<int>  $sourceIds
     */
    private function singleMappedLeaf(array $sourceIds, int $targetVersionId): ?Account
    {
        $forwardIds = AccountMapping::query()
            ->whereIn('source_account_id', $sourceIds)
            ->pluck('target_account_id')
            ->all();
        $backwardIds = AccountMapping::query()
            ->whereIn('target_account_id', $sourceIds)
            ->pluck('source_account_id')
            ->all();
        $candidateIds = array_values(array_unique(array_merge($forwardIds, $backwardIds)));

        if ($candidateIds === []) {
            return null;
        }

        $candidates = Account::query()
            ->where('coa_version_id', $targetVersionId)
            ->whereIn('id', $candidateIds)
            ->where('is_active', true)
            ->whereDoesntHave('children')
            ->get();

        return $candidates->count() === 1 ? $candidates->first() : null;
    }
}

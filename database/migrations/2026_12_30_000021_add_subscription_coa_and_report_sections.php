<?php

use App\Models\Account;
use App\Models\CoaVersion;
use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Akun COA langganan berulang (T4A-PR1, #1075), idempoten per COA version:
 *
 * - 41200 Subscription & Recurring Revenue (pendapatan, kredit) di bawah grup 40000.
 * - 21310 Deferred Subscription Revenue (kewajiban lancar, kredit) di bawah grup 21000.
 *
 * Setting GL langganan hanya diisi bila masih kosong, dan dari COA 2026 Enhanced (fallback COA aktif terbaru bila tidak ada).
 * Section laporan `operating_revenue` menerima kode 41200 lewat merge array JSON langsung
 * (tanpa menimpa kustomisasi pengguna dan tanpa memanggil seeder konfigurasi laporan).
 */
return new class extends Migration
{
    private const TARGET_COA_NAME = 'COA 2026 Enhanced';

    private const REVENUE_CODE = '41200';

    private const DEFERRED_CODE = '21310';

    public function up(): void
    {
        CoaVersion::query()->each(function (CoaVersion $coaVersion): void {
            $this->ensureAccount($coaVersion, '40000', [
                'code' => self::REVENUE_CODE,
                'name' => 'Subscription & Recurring Revenue',
                'type' => 'revenue',
                'normal_balance' => 'credit',
                'level' => 2,
            ]);

            $this->ensureAccount($coaVersion, '21000', [
                'code' => self::DEFERRED_CODE,
                'name' => 'Deferred Subscription Revenue',
                'type' => 'liability',
                'sub_type' => 'current_liability',
                'normal_balance' => 'credit',
                'level' => 3,
                'is_cash_flow' => false,
            ]);
        });

        $target = CoaVersion::query()->where('name', self::TARGET_COA_NAME)->first()
            ?? CoaVersion::query()->where('status', 'active')->orderByDesc('id')->first();

        if ($target !== null) {
            $this->fillSettingIfEmpty('subscription_revenue_account_id', $this->accountId($target, self::REVENUE_CODE));
            $this->fillSettingIfEmpty('subscription_deferred_revenue_account_id', $this->accountId($target, self::DEFERRED_CODE));
        }

        $this->mergeRevenueSectionCode();
    }

    public function down(): void
    {
        Setting::query()
            ->whereIn('key', ['subscription_revenue_account_id', 'subscription_deferred_revenue_account_id'])
            ->update(['value' => null]);

        $this->mergeRevenueSectionCode(remove: true);

        Account::query()
            ->whereIn('code', [self::REVENUE_CODE, self::DEFERRED_CODE])
            ->whereDoesntHave('children')
            ->whereDoesntHave('journalLines')
            ->delete();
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

        Account::query()->create([
            ...$attributes,
            'coa_version_id' => $coaVersion->id,
            'parent_id' => $parent?->id,
            'level' => $parent ? $parent->level + 1 : $attributes['level'],
            'is_active' => true,
        ]);
    }

    private function accountId(CoaVersion $coaVersion, string $code): ?int
    {
        $id = Account::query()->where('coa_version_id', $coaVersion->id)->where('code', $code)->value('id');

        return $id === null ? null : (int) $id;
    }

    private function fillSettingIfEmpty(string $key, ?int $accountId): void
    {
        if ($accountId === null) {
            return;
        }

        $current = Setting::query()->where('key', $key)->value('value');

        if ($current !== null && trim((string) $current) !== '') {
            return;
        }

        Setting::query()->updateOrCreate(
            ['key' => $key],
            ['group' => 'accounting', 'value' => (string) $accountId, 'type' => 'string'],
        );
    }

    /**
     * Merge idempoten kode 41200 ke `report_sections.account_codes` section `operating_revenue`
     * pada laporan laba rugi. Section dengan `account_codes` null (memakai filter tipe) dibiarkan.
     */
    private function mergeRevenueSectionCode(bool $remove = false): void
    {
        if (! Schema::hasTable('report_sections') || ! Schema::hasColumn('report_sections', 'account_codes')) {
            return;
        }

        $configurationIds = DB::table('report_configurations')->where('code', 'income_statement')->pluck('id');

        $sections = DB::table('report_sections')
            ->whereIn('report_configuration_id', $configurationIds)
            ->where('code', 'operating_revenue')
            ->whereNotNull('account_codes')
            ->get(['id', 'account_codes']);

        foreach ($sections as $section) {
            $decoded = json_decode((string) $section->account_codes, true);

            if (! is_array($decoded)) {
                continue;
            }

            $codes = array_values(array_map('strval', $decoded));
            $hasCode = in_array(self::REVENUE_CODE, $codes, true);

            if ($remove) {
                $merged = array_values(array_diff($codes, [self::REVENUE_CODE]));
            } elseif ($hasCode) {
                continue;
            } else {
                $merged = [...$codes, self::REVENUE_CODE];
                sort($merged, SORT_STRING);
            }

            if ($merged === $codes) {
                continue;
            }

            DB::table('report_sections')
                ->where('id', $section->id)
                ->update(['account_codes' => json_encode($merged, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
        }
    }
};

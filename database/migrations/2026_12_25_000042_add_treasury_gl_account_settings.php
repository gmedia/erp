<?php

use App\Models\Account;
use App\Models\CoaVersion;
use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * Akun GL Treasury (T3B-PR1, #1036), idempoten per COA version:
 *
 * - 11350 Employee Cash Advance (aset, debit)              : uang muka karyawan.
 * - 21250 Expense Reimbursement Payable (kewajiban, kredit): utang klaim beban.
 *
 * Setting `treasury_*` hanya diisi bila belum ada atau kosong, agar konfigurasi admin tidak tertimpa.
 */
return new class extends Migration
{
    /** @var array<string, string> */
    private const SETTING_CODES = [
        'treasury_petty_cash_default_account_id' => '11120',
        'treasury_employee_advance_account_id' => '11350',
        'treasury_expense_payable_account_id' => '21250',
    ];

    /** Nama COA yang menjadi sumber backfill setting treasury. */
    private const TARGET_COA_NAME = 'COA 2026 Enhanced';

    public function up(): void
    {
        // 1) Pastikan ketiga kunci setting ada (kosong), agar admin bisa melihat & mengisinya.
        foreach (array_keys(self::SETTING_CODES) as $key) {
            Setting::query()->firstOrCreate(
                ['key' => $key],
                ['group' => 'accounting', 'value' => null, 'type' => 'string'],
            );
        }

        // 2) Pastikan akun 11350 & 21250 ada per COA version.
        CoaVersion::query()->each(function (CoaVersion $coaVersion): void {
            $this->ensureAccount($coaVersion, '11000', [
                'code' => '11350',
                'name' => 'Employee Cash Advance',
                'type' => 'asset',
                'sub_type' => 'current_asset',
                'normal_balance' => 'debit',
                'level' => 3,
                'is_cash_flow' => false,
            ]);

            $this->ensureAccount($coaVersion, '21000', [
                'code' => '21250',
                'name' => 'Expense Reimbursement Payable',
                'type' => 'liability',
                'sub_type' => 'current_liability',
                'normal_balance' => 'credit',
                'level' => 3,
                'is_cash_flow' => false,
            ]);
        });

        // 3) Backfill KHUSUS dari COA 2026 Enhanced. Fallback hanya bila COA itu tidak ada.
        $target = CoaVersion::query()->where('name', self::TARGET_COA_NAME)->first();

        $lookup = fn (string $code): ?int => $target !== null
            ? Account::query()->where('coa_version_id', $target->id)->where('code', $code)->value('id')
            : Account::query()
                ->where('code', $code)
                ->whereHas('coaVersion', fn ($query) => $query->where('status', 'active'))
                ->orderBy('id')
                ->value('id');

        $this->fillSettingIfEmpty('treasury_petty_cash_default_account_id', $lookup(self::SETTING_CODES['treasury_petty_cash_default_account_id']));
        $this->fillSettingIfEmpty('treasury_employee_advance_account_id', $lookup('11350'));
        $this->fillSettingIfEmpty('treasury_expense_payable_account_id', $lookup('21250'));
    }

    public function down(): void
    {
        Setting::query()->whereIn('key', array_keys(self::SETTING_CODES))->delete();
        Account::query()->whereIn('code', ['11350', '21250'])->delete();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function ensureAccount(CoaVersion $coaVersion, string $parentCode, array $attributes): ?Account
    {
        $existing = Account::query()
            ->where('coa_version_id', $coaVersion->id)
            ->where('code', $attributes['code'])
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $parent = Account::query()
            ->where('coa_version_id', $coaVersion->id)
            ->where('code', $parentCode)
            ->first();

        return Account::query()->create([
            ...$attributes,
            'coa_version_id' => $coaVersion->id,
            'parent_id' => $parent?->id,
            'level' => $parent ? $parent->level + 1 : $attributes['level'],
            'is_active' => true,
        ]);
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
};

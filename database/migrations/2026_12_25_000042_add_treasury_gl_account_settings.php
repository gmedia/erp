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

    public function up(): void
    {
        CoaVersion::query()->each(function (CoaVersion $coaVersion): void {
            $advance = $this->ensureAccount($coaVersion, '11000', [
                'code' => '11350',
                'name' => 'Employee Cash Advance',
                'type' => 'asset',
                'sub_type' => 'current_asset',
                'normal_balance' => 'debit',
                'level' => 3,
                'is_cash_flow' => false,
            ]);

            $payable = $this->ensureAccount($coaVersion, '21000', [
                'code' => '21250',
                'name' => 'Expense Reimbursement Payable',
                'type' => 'liability',
                'sub_type' => 'current_liability',
                'normal_balance' => 'credit',
                'level' => 3,
                'is_cash_flow' => false,
            ]);

            $this->fillSettingIfEmpty('treasury_employee_advance_account_id', $advance?->id);
            $this->fillSettingIfEmpty('treasury_expense_payable_account_id', $payable?->id);
        });

        $pettyCash = Account::query()->where('code', self::SETTING_CODES['treasury_petty_cash_default_account_id'])->value('id');
        $this->fillSettingIfEmpty('treasury_petty_cash_default_account_id', $pettyCash);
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

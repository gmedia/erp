<?php

namespace App\Imports;

use App\Models\Account;
use App\Models\Setting;
use App\Services\Operations\CoaIndustryPresetCatalog;
use Illuminate\Support\Str;

/**
 * Impor Bagan Akun ke satu versi COA (#2052). Akun dipakai bersama semua perusahaan, jadi cakupannya versi COA.
 *
 * Akun yang sudah ada tidak pernah diubah, termasuk secara tidak langsung: akun yang mendapat anak pertama menjadi akun
 * kelompok dan tidak lagi menerima jurnal, sehingga akun yang dipakai jurnal tidak boleh dijadikan induk.
 */
class AccountImport extends MasterImport
{
    /** @var array<string, Account|null> akun induk per kode, termasuk yang dibuat dari baris sebelumnya */
    private array $accountsByCode = [];

    public function __construct(private readonly int $coaVersionId) {}

    public static function columns(): array
    {
        return [
            'code' => self::TEXT,
            'name' => self::TEXT,
            'type' => self::OPTION,
            'normal_balance' => self::OPTION,
            'parent_code' => self::TEXT,
            'sub_type' => self::OPTION,
            'is_active' => self::OPTION,
            'is_cash_flow' => self::OPTION,
            'description' => self::TEXT,
        ];
    }

    protected function identityColumn(): string
    {
        return 'code';
    }

    protected function identityIsTaken(array $row, array $lookups): bool
    {
        return Account::query()->where('coa_version_id', $this->coaVersionId)->where('code', $row['code'])->exists();
    }

    protected function alreadyExistsMessage(string $value): string
    {
        return __('import_rows.account_already_exists', ['value' => $value]);
    }

    protected function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', $this->optionRule(['asset', 'liability', 'equity', 'revenue', 'expense'])],
            // Boleh berbeda dari saldo normal induknya, mis. akumulasi penyusutan di bawah aset.
            'normal_balance' => ['required', $this->optionRule(['debit', 'credit'])],
            'parent_code' => ['nullable', 'string'],
            'sub_type' => [
                'nullable',
                $this->optionRule(['current_asset', 'non_current_asset', 'current_liability', 'non_current_liability']),
            ],
            'is_active' => ['nullable', $this->optionRule(self::YES_NO)],
            'is_cash_flow' => ['nullable', $this->optionRule(self::YES_NO)],
            'description' => ['nullable', 'string', 'max:10000'],
        ];
    }

    protected function lookups(): array
    {
        // Induk dicari per baris di rejectRow(), karena bisa baru dibuat dari baris sebelumnya.
        return [];
    }

    protected function rejectRow(array $row, array $lookups): ?array
    {
        $code = $row['parent_code'];

        if ($code === null) {
            return null;
        }

        $parent = $this->findParent($code);

        return match (true) {
            $parent === null => [
                'field' => 'parent_code',
                'message' => __('import_rows.parent_account_not_found', ['value' => $code]),
            ],
            $parent->type !== $row['type'] => [
                'field' => 'type',
                'message' => __('import_rows.parent_account_type_mismatch', ['value' => $code, 'type' => $parent->type]),
            ],
            ! $this->mayHaveChildren($parent) => [
                'field' => 'parent_code',
                'message' => __('import_rows.parent_account_in_use', ['value' => $code]),
            ],
            default => null,
        };
    }

    protected function createRecord(array $row, array $lookups): void
    {
        $parent = $row['parent_code'] !== null ? $this->findParent($row['parent_code']) : null;

        $this->accountsByCode[Str::lower($row['code'])] = Account::query()->create([
            'coa_version_id' => $this->coaVersionId,
            'parent_id' => $parent?->id,
            'code' => $row['code'],
            'name' => $row['name'],
            'type' => $row['type'],
            'sub_type' => $row['sub_type'],
            'normal_balance' => $row['normal_balance'],
            'level' => $parent !== null ? $parent->level + 1 : 1,
            'is_active' => $row['is_active'] !== 'no',
            'is_cash_flow' => $row['is_cash_flow'] === 'yes',
            'description' => $row['description'],
        ]);
    }

    private function findParent(string $code): ?Account
    {
        return $this->accountsByCode[Str::lower($code)] ??= Account::query()
            ->where('coa_version_id', $this->coaVersionId)
            ->where('code', $code)
            ->first();
    }

    private function mayHaveChildren(Account $account): bool
    {
        return $account->wasRecentlyCreated
            || $account->children()->exists()
            || ! $this->receivesJournals($account);
    }

    /**
     * Akun sistem (kode bawaan atau dipilih di pengaturan) atau akun yang sudah punya baris jurnal.
     */
    private function receivesJournals(Account $account): bool
    {
        return in_array($account->code, CoaIndustryPresetCatalog::baseLeafCodes(), true)
            || $account->journalLines()->exists()
            || Setting::query()
                ->where('key', 'like', '%\_account\_id')
                ->where('value', (string) $account->id)
                ->exists();
    }
}

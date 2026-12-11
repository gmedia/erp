<?php

namespace App\Http\Requests\BankReconciliationRules;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\BankReconciliationRule;

/**
 * Validasi aturan auto-match rekonsiliasi bank (T5B-PR9, #1301).
 *
 * `company_id` tidak diterima dari klien; controller menstempel perusahaan aktif.
 * Pola referensi dan kata kunci deskripsi adalah pencocokan literal, bukan regex.
 */
class SaveBankReconciliationRuleRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate): array
    {
        $required = $isCreate ? 'required' : 'sometimes';

        return [
            'name' => ['bail', $required, 'string', 'max:120'],
            'bank_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'priority' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'is_active' => ['sometimes', 'boolean'],
            'date_tolerance_days' => [
                'sometimes',
                'integer',
                'min:' . BankReconciliationRule::MIN_DATE_TOLERANCE_DAYS,
                'max:' . BankReconciliationRule::MAX_DATE_TOLERANCE_DAYS,
            ],
            // Regex menolak angka > decimal(18,2) dan notasi eksponen (mis. `1e2`) sebelum
            // pembandingan float/BCMath; `max:` terlewati oleh float IEEE-754 sehingga
            // MariaDB bisa menolak dengan 500. Batas: 16 digit utuh + maksimal 2 desimal.
            'amount_tolerance' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2', 'regex:/^\d{1,16}(?:\.\d{1,2})?$/'],
            'reference_pattern' => ['nullable', 'string', 'max:120'],
            'description_keyword' => ['nullable', 'string', 'max:120'],
            'auto_confirm_exact' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::rulesFor(true);
    }
}

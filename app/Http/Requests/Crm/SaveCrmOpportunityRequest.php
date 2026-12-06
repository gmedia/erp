<?php

namespace App\Http\Requests\Crm;

use App\Http\Requests\AuthorizedFormRequest;
use Closure;

/**
 * Validasi bersama store & update peluang CRM (T2C-PR3, #1009).
 *
 * `opportunity_number`, `branch_id`, `stage`, dan `status` immutable pada update: `missing`
 * menolak keberadaan key apa pun (termasuk null/""). Stage hanya berubah lewat endpoint transition;
 * status tertutup lewat transition atau convert.
 */
class SaveCrmOpportunityRequest extends AuthorizedFormRequest
{
    /**
     * Aturan tanpa bergantung pada konteks HTTP, agar controller bisa memanggilnya langsung.
     *
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate): array
    {
        // Create: title wajib; probability, expected_amount, currency opsional (default dari server).
        // Update: kolom NOT NULL tidak boleh null/"" (422, bukan 500 1048) bila dikirim.
        $title = $isCreate ? 'required' : 'sometimes|required';
        $defaulted = $isCreate ? 'sometimes' : 'sometimes|required';

        return [
            'opportunity_number' => $isCreate ? 'nullable|string|max:64|unique:crm_opportunities,opportunity_number' : 'missing',
            'branch_id' => $isCreate ? ['bail', 'required', self::positiveIntRule(), 'exists:branches,id'] : 'missing',
            'customer_id' => ['nullable', self::positiveIntRule()],
            'crm_lead_id' => ['nullable', self::positiveIntRule()],
            'owner_id' => 'nullable|integer|exists:users,id',
            'title' => $title . '|string|max:255',
            'probability' => $defaulted . '|integer|between:0,100',
            'expected_amount' => $defaulted . '|numeric|min:0|regex:/^\d{1,16}(\.\d{1,2})?\z/',
            'currency' => $defaulted . '|string|size:3',
            'expected_close_date' => 'nullable|date_format:Y-m-d',
            'notes' => 'nullable|string|max:5000',
            'stage' => $isCreate ? 'prohibited' : 'missing',
            'status' => $isCreate ? 'prohibited' : 'missing',
        ];
    }

    /**
     * Hanya integer positif atau string digit positif tanpa tanda/spasi/desimal yang lolos.
     * Menolak true, false, 2.0, "+2", 0, -1, [1], "abc" dengan 422 sebelum `exists:` dijalankan.
     */
    public static function positiveIntRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $valid = (is_int($value) && $value > 0)
                || (is_string($value) && preg_match('/^[1-9]\d*\z/', $value) === 1);

            if (! $valid) {
                $fail(__('crm.opportunity_id_invalid'));
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::rulesFor($this->isMethod('POST'));
    }
}

<?php

namespace App\Http\Requests\Tax;

use App\Models\WithholdingTaxSlip;
use Illuminate\Validation\Rule;

/**
 * Ubah Bukti Potong PPh (hanya saat draft; dicek di action).
 *
 * Partial PUT: kolom NOT NULL memakai `sometimes` + `required` (tanpa `nullable`), sama seperti
 * UpdateTaxInvoiceRequest, sehingga `null` eksplisit ditolak 422, bukan 500.
 */
class UpdateWithholdingTaxSlipRequest extends WithholdingTaxSlipRequest
{
    /** Kolom NOT NULL di tabel: tidak boleh dikirim null pada PUT. */
    private const NOT_NULL_FIELDS = [
        'slip_number',
        'slip_date',
        'tax_rule_id',
        'dpp_amount',
        'counterparty_name',
        'currency',
        'tax_exchange_rate',
    ];

    /**
     * Masa pajak berpasangan (`required_with`) harus tetap aktif pada partial PUT: tidak boleh
     * dibungkus `sometimes`, karena `sometimes` menonaktifkan aturan saat key di-omit.
     */
    private const PAIRED_PERIOD_FIELDS = [
        'tax_period_month',
        'tax_period_year',
    ];

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $rules = [];

        foreach ($this->commonRules() as $field => $fieldRules) {
            if (in_array($field, self::PAIRED_PERIOD_FIELDS, true)) {
                $rules[$field] = $fieldRules;

                continue;
            }

            $rules[$field] = in_array($field, self::NOT_NULL_FIELDS, true)
                ? $this->makeRequiredSometimes($fieldRules)
                : $this->makeSometimes($fieldRules);
        }

        return array_merge($rules, [
            'direction' => ['sometimes', 'required', 'string', Rule::in([
                WithholdingTaxSlip::DIRECTION_RECEIVABLE_CREDIT,
                WithholdingTaxSlip::DIRECTION_PAYABLE_WITHHELD,
            ])],
        ]);
    }

    /**
     * Keunikan dicek terhadap nomor tersimpan bila `slip_number` tidak dikirim, sehingga pergantian
     * direction tetap diperiksa dan tidak pernah lolos ke unique index (500).
     *
     * @return array{branch_id: int, direction: string, ignore_id: int|null}|null
     */
    protected function scopeForNumberUniqueness(): ?array
    {
        $slip = $this->route('withholding_tax_slip');

        if (! $slip instanceof WithholdingTaxSlip) {
            return null;
        }

        $direction = $this->input('direction', $slip->direction);

        return [
            'branch_id' => (int) $slip->branch_id,
            'direction' => is_string($direction) ? $direction : (string) $slip->direction,
            'ignore_id' => (int) $slip->getKey(),
        ];
    }

    /**
     * @param  array<int, mixed>  $rules
     * @return array<int, mixed>
     */
    private function makeSometimes(array $rules): array
    {
        return ['sometimes', ...array_values(array_filter(
            $rules,
            static fn (mixed $rule): bool => $rule !== 'required',
        ))];
    }

    /**
     * NOT NULL: `sometimes` + `required` tanpa `nullable` (null eksplisit ditolak).
     * `required` dipaksa eksplisit karena beberapa kolom (mis. currency, tax_exchange_rate)
     * di commonRules() hanya memakai `nullable`.
     *
     * @param  array<int, mixed>  $rules
     * @return array<int, mixed>
     */
    private function makeRequiredSometimes(array $rules): array
    {
        $filtered = array_values(array_filter(
            $rules,
            static fn (mixed $rule): bool => $rule !== 'nullable' && $rule !== 'required',
        ));

        return ['sometimes', 'required', ...$filtered];
    }
}

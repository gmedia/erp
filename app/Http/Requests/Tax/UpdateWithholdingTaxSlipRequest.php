<?php

namespace App\Http\Requests\Tax;

use App\Models\WithholdingTaxSlip;
use Illuminate\Validation\Rule;

/**
 * Ubah Bukti Potong PPh (hanya saat draft; dicek di action). Field wajib memakai `sometimes`.
 */
class UpdateWithholdingTaxSlipRequest extends WithholdingTaxSlipRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $rules = [];

        foreach ($this->commonRules() as $field => $fieldRules) {
            $rules[$field] = $this->makeSometimes($fieldRules);
        }

        return array_merge($rules, [
            'direction' => ['sometimes', 'required', 'string', Rule::in([
                WithholdingTaxSlip::DIRECTION_RECEIVABLE_CREDIT,
                WithholdingTaxSlip::DIRECTION_PAYABLE_WITHHELD,
            ])],
        ]);
    }

    /**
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
}

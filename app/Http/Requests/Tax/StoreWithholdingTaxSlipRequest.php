<?php

namespace App\Http\Requests\Tax;

use App\Models\WithholdingTaxSlip;
use Illuminate\Validation\Rule;

/**
 * Buat Bukti Potong PPh (draft). Arah menentukan tautan: receivable_credit -> customer_invoice_id,
 * payable_withheld -> supplier_bill_id.
 */
class StoreWithholdingTaxSlipRequest extends WithholdingTaxSlipRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return array_merge($this->commonRules(), [
            'direction' => ['required', 'string', Rule::in([
                WithholdingTaxSlip::DIRECTION_RECEIVABLE_CREDIT,
                WithholdingTaxSlip::DIRECTION_PAYABLE_WITHHELD,
            ])],
            // Diabaikan untuk user ber-scope cabang (dipaksa ke cabang caller oleh controller);
            // wajib hanya untuk user tanpa scope (all-branches).
            'branch_id' => ['nullable', 'integer', 'min:1', 'exists:branches,id'],
        ]);
    }

    /**
     * Uniqueness memakai cabang efektif: scope caller bila ada, selain itu branch_id payload.
     *
     * @return array{branch_id: int, direction: string, ignore_id: int|null}|null
     */
    protected function scopeForNumberUniqueness(): ?array
    {
        $direction = $this->input('direction');
        $branchId = $this->resolveBranchScope(null) ?? (is_numeric($this->input('branch_id')) ? (int) $this->input('branch_id') : null);

        if (! is_string($direction) || $branchId === null) {
            return null;
        }

        return [
            'branch_id' => $branchId,
            'direction' => $direction,
            'ignore_id' => null,
        ];
    }
}

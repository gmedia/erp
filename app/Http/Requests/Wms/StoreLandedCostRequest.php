<?php

namespace App\Http\Requests\Wms;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Wms\Concerns\ValidatesLandedCostPayload;
use Illuminate\Validation\Validator;

/**
 * Validasi landed cost baru (T2B-PR7, #1015).
 *
 * Cabang payload diperiksa di authorize() (404 seragam) SEBELUM aturan lain. Penentuan kurs
 * (IDR = 1, asing = resolve commercial_psak10 bila tidak dikirim) dilakukan di controller.
 */
class StoreLandedCostRequest extends AuthorizedFormRequest
{
    use ValidatesLandedCostPayload;

    public function authorize(): bool
    {
        $this->ensureBranchInAllowedScope($this->input('branch_id'));

        return parent::authorize();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->landedCostRules(partial: false);
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->assertGoodsReceiptVisible($validator, $this->input('goods_receipt_id')),
            fn (Validator $validator) => $this->assertFxRateConsistent($validator),
            fn (Validator $validator) => $this->assertTotalsWithinLimit($validator),
        ];
    }
}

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
        ];
    }

    /**
     * IDR wajib kurs tepat 1. Mata uang asing: kurs (bila dikirim) harus desimal polos positif.
     */
    protected function assertFxRateConsistent(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['currency', 'exchange_rate'])) {
            return;
        }

        $currency = strtoupper((string) $this->input('currency', 'IDR'));
        $rate = $this->input('exchange_rate');

        if ($rate === null || $rate === '' || ! is_string($rate)) {
            return;
        }

        if ($currency === 'IDR' && bccomp($rate, '1', 6) !== 0) {
            $validator->errors()->add('exchange_rate', __('wms.landed_cost_fx_idr_must_be_one'));

            return;
        }

        if (bccomp($rate, '0', 6) <= 0) {
            $validator->errors()->add('exchange_rate', __('wms.landed_cost_fx_rate_invalid'));
        }
    }
}

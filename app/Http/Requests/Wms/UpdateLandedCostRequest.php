<?php

namespace App\Http\Requests\Wms;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Wms\Concerns\ValidatesLandedCostPayload;
use App\Models\LandedCost;
use Illuminate\Validation\Validator;

/**
 * Ubah landed cost draft (T2B-PR7, #1015).
 *
 * Field identitas (`landed_cost_number`, `status`, `branch_id`) dan dokumen (`goods_receipt_id`)
 * tidak boleh diubah: adanya kunci di payload (walau null) ditolak 422 via aturan `missing`.
 * Cabang asal diperiksa di authorize() (404) sebelum validasi ini dijalankan.
 */
class UpdateLandedCostRequest extends AuthorizedFormRequest
{
    use ValidatesLandedCostPayload;

    public function authorize(): bool
    {
        $landedCost = $this->route('landedCost');

        if ($landedCost instanceof LandedCost) {
            $this->ensureBranchInAllowedScope($landedCost->branch_id);
        }

        return parent::authorize();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = $this->landedCostRules(partial: true);

        unset($rules['branch_id'], $rules['goods_receipt_id']);

        return $rules + [
            'landed_cost_number' => ['missing'],
            'branch_id' => ['missing'],
            'goods_receipt_id' => ['missing'],
            'status' => ['missing'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $immutable = __('wms.landed_cost_field_immutable');

        return [
            'landed_cost_number.missing' => $immutable,
            'branch_id.missing' => $immutable,
            'goods_receipt_id.missing' => $immutable,
            'status.missing' => $immutable,
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        $landedCost = $this->route('landedCost');
        $current = $landedCost instanceof LandedCost ? $landedCost : null;

        return [
            fn (Validator $validator) => $this->assertFxRateConsistent($validator, $current),
            fn (Validator $validator) => $this->assertTotalsWithinLimit($validator, $current),
        ];
    }
}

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
 * tidak boleh diubah: dikirim pun ditolak 422. Cabang asal diperiksa di controller (404) sebelum
 * validasi ini dijalankan lewat authorize().
 */
class UpdateLandedCostRequest extends AuthorizedFormRequest
{
    use ValidatesLandedCostPayload;

    /**
     * Field yang tidak boleh diubah setelah dibuat. Adanya kunci (termasuk null) ditolak.
     */
    private const IMMUTABLE_FIELDS = ['landed_cost_number', 'status', 'branch_id', 'goods_receipt_id'];

    public function authorize(): bool
    {
        $landedCost = $this->route('landedCost');

        if ($landedCost instanceof LandedCost) {
            $this->ensureLandedCostInAllowedBranch($landedCost);
        }

        return parent::authorize();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->landedCostRules(partial: true);
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectImmutableFields($validator),
        ];
    }

    /**
     * Kunci identitas yang muncul di payload (walau null/kosong) ditolak 422, agar tidak
     * menembus ke kolom NOT NULL (HTTP 500 `1048`).
     */
    protected function rejectImmutableFields(Validator $validator): void
    {
        foreach (self::IMMUTABLE_FIELDS as $field) {
            if ($this->exists($field)) {
                $validator->errors()->add($field, __('wms.landed_cost_field_immutable'));
            }
        }
    }

    /**
     * 404 seragam bila landed cost berada di luar cabang user.
     */
    private function ensureLandedCostInAllowedBranch(LandedCost $landedCost): void
    {
        $this->ensureBranchInAllowedScope($landedCost->branch_id);
    }
}

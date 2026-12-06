<?php

namespace App\Http\Requests\Wms;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Wms\Concerns\ValidatesReorderPointPayload;
use App\Models\WarehouseReorderPoint;
use Illuminate\Validation\Validator;

/**
 * Validasi pembaruan titik pemesanan ulang (T2B-PR5, #1000).
 *
 * Partial update: field `sometimes`. `lead_time_days` (NOT NULL) tidak boleh `null`.
 * Pasangan min/max dicek terhadap nilai efektif (nilai baru atau nilai tersimpan).
 */
class UpdateWarehouseReorderPointRequest extends AuthorizedFormRequest
{
    use ValidatesReorderPointPayload;

    /**
     * Cek cabang dijalankan sebelum validasi payload: record cabang lain -> 404 (bukan 422).
     */
    public function authorize(): bool
    {
        $point = $this->currentPoint();

        if ($point !== null) {
            $this->ensureReorderPointInAllowedBranch($point);
        }

        $this->ensureWarehouseInAllowedBranch($this->input('warehouse_id'));

        return parent::authorize();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->reorderPointRules(partial: true, current: $this->currentPoint());
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->assertEffectiveQuantityOrder($validator, $this->currentPoint()),
            fn (Validator $validator) => $this->assertUniqueEffectivePair($validator, $this->currentPoint()),
        ];
    }

    private function currentPoint(): ?WarehouseReorderPoint
    {
        $point = $this->route('warehouseReorderPoint');

        return $point instanceof WarehouseReorderPoint ? $point : null;
    }
}

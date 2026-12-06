<?php

namespace App\Http\Requests\Wms;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Wms\Concerns\ValidatesReorderPointPayload;
use Illuminate\Validation\Validator;

/**
 * Validasi titik pemesanan ulang baru (T2B-PR5, #1000).
 *
 * Cabang gudang diperiksa di authorize() (404 seragam) SEBELUM aturan unik dievaluasi, agar
 * `(gudang cabang lain, produk ada)` tidak menjadi oracle 422 duplicate.
 */
class StoreWarehouseReorderPointRequest extends AuthorizedFormRequest
{
    use ValidatesReorderPointPayload;

    /**
     * Cek cabang gudang dijalankan sebelum aturan unik (pasangan gudang-produk) dievaluasi.
     */
    public function authorize(): bool
    {
        $this->ensureWarehouseInAllowedBranch($this->input('warehouse_id'));

        return parent::authorize();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->reorderPointRules(partial: false, current: null);
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->assertEffectiveQuantityOrder($validator, null),
            fn (Validator $validator) => $this->assertUniqueEffectivePair($validator, null),
        ];
    }
}

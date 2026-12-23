<?php

namespace App\Http\Requests\InventoryStocktakes;

use App\Http\Requests\AbstractProductUnitItemsUpdateRequest;
use App\Support\Concurrency\StaleRecordGuard;

class UpdateInventoryStocktakeItemsRequest extends AbstractProductUnitItemsUpdateRequest
{
    /**
     * Hitungan baris dari antrean offline membawa `updated_at` stocktake induk (T5C2-PR2, #1369).
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            StaleRecordGuard::FIELD => ['sometimes', 'nullable', 'date'],
        ]);
    }

    protected function additionalItemRules(): array
    {
        return [
            // Tanpa `integer`, "05" lolos dari pemeriksaan perusahaan padahal MariaDB membacanya sebagai 5.
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.system_quantity' => ['required', 'numeric', 'min:0'],
            'items.*.counted_quantity' => ['nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string'],
        ];
    }
}

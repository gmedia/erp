<?php

namespace App\Http\Requests\InventoryStocktakes;

use App\Http\Requests\AuthorizedFormRequest;

abstract class AbstractInventoryStocktakeRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    protected function inventoryStocktakeBaseRules(): array
    {
        return [
            // Tanpa `integer`, "05" lolos dari pemeriksaan perusahaan padahal MariaDB membacanya sebagai 5.
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'stocktake_date' => ['required', 'date'],
            'status' => ['required', 'string', 'in:draft,in_progress,completed,cancelled'],
            'product_category_id' => ['nullable', 'exists:product_categories,id'],
            'notes' => ['nullable', 'string'],
        ];
    }

    /**
     * @return array<string, array<int, string>>
     */
    protected function inventoryStocktakeItemRules(): array
    {
        return [
            'items' => ['nullable', 'array'],
            'items.*.product_id' => ['required_with:items', 'integer', 'exists:products,id'],
            'items.*.unit_id' => ['required_with:items', 'exists:units,id'],
            'items.*.system_quantity' => ['required_with:items', 'numeric', 'min:0'],
            'items.*.counted_quantity' => ['nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string'],
        ];
    }
}

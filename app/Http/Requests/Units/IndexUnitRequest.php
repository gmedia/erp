<?php

namespace App\Http\Requests\Units;

use App\Http\Requests\SimpleCrudIndexRequest;

class IndexUnitRequest extends SimpleCrudIndexRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            // Hanya satuan yang sah untuk produk ini: satuan stok dan satuan tambahannya (#2246).
            'product_id' => ['nullable', 'integer', 'exists:products,id'],
            'stock_unit_only' => ['nullable', 'boolean'],
        ]);
    }
}

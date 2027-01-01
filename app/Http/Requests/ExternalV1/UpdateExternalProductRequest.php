<?php

namespace App\Http\Requests\ExternalV1;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Payload pembaruan produk API eksternal v1 (Issue #2306).
 *
 * Hanya field non-akuntansi aman yang boleh diubah; field identitas/akuntansi ditolak `prohibited`.
 */
class UpdateExternalProductRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'company_id' => ['sometimes', 'nullable', 'integer'],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'selling_price' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2', 'max:9999999999999.99'],
            'status' => ['sometimes', 'string', 'in:active,inactive,discontinued'],
            'is_active' => ['sometimes', 'boolean'],
            'code' => ['prohibited'],
            'cost' => ['prohibited'],
            'product_category_id' => ['prohibited'],
            'category_code' => ['prohibited'],
            'unit_id' => ['prohibited'],
            'unit_code' => ['prohibited'],
            'branch_id' => ['prohibited'],
        ];
    }
}

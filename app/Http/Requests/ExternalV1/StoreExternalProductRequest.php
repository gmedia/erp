<?php

namespace App\Http\Requests\ExternalV1;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Payload pembuatan produk API eksternal v1 (Issue #2306).
 *
 * Validasi bentuk saja; resolusi kategori/satuan, cakupan perusahaan/cabang, dan keunikan kode
 * ditangani controller agar rujukan lintas perusahaan selalu 403 (anti-oracle) sebelum validasi DB.
 */
class StoreExternalProductRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'company_id' => ['sometimes', 'nullable', 'integer'],
            'branch_id' => ['sometimes', 'nullable', 'integer'],
            'code' => ['required', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'type' => ['sometimes', 'string', 'in:raw_material,work_in_progress,finished_good,purchased_good,service'],
            'product_category_id' => ['required_without:category_code', 'nullable', 'integer'],
            'category_code' => ['required_without:product_category_id', 'nullable', 'string', 'max:64'],
            'unit_id' => ['required_without:unit_code', 'nullable', 'integer'],
            'unit_code' => ['required_without:unit_id', 'nullable', 'string', 'max:64'],
            'cost' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2', 'max:9999999999999.99'],
            'selling_price' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2', 'max:9999999999999.99'],
            'billing_model' => ['sometimes', 'string', 'in:one_time,subscription,both'],
            'status' => ['sometimes', 'string', 'in:active,inactive,discontinued'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}

<?php

namespace App\Http\Requests\Wms;

use App\Http\Requests\AuthorizedFormRequest;
use Illuminate\Validation\Rule;

/**
 * Validasi pembuatan draf PurchaseRequest 1-klik dari titik pemesanan ulang (T2B-PR5, #1000).
 */
class GenerateReorderPurchaseRequestRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.reorder_point_ulid' => ['required', 'string', 'size:26', 'distinct:ignore_case'],
            'items.*.quantity' => ['nullable', 'numeric', 'min:0.01', 'regex:/^\d+(\.\d{1,4})?$/'],
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')],
            'priority' => ['nullable', 'string', Rule::in(['low', 'normal', 'high', 'urgent'])],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}

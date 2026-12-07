<?php

namespace App\Http\Resources\Hr;

use App\Models\PayrollComponent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property PayrollComponent $resource
 */
class PayrollComponentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'ulid' => $this->resource->ulid,
            'code' => $this->resource->code,
            'name' => $this->resource->name,
            'type' => $this->resource->type,
            'is_taxable' => (bool) $this->resource->is_taxable,
            'is_bpjs_kesehatan_base' => (bool) $this->resource->is_bpjs_kesehatan_base,
            'is_bpjs_ketenagakerjaan_base' => (bool) $this->resource->is_bpjs_ketenagakerjaan_base,
            'is_fixed_allowance' => (bool) $this->resource->is_fixed_allowance,
            'calculation_type' => $this->resource->calculation_type,
            'gl_account_id' => $this->resource->gl_account_id,
            'sort_order' => (int) $this->resource->sort_order,
            'is_active' => (bool) $this->resource->is_active,
        ];
    }
}

<?php

namespace App\Http\Resources\Hr;

use App\Models\BpjsRateConfig;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property BpjsRateConfig $resource
 */
class BpjsRateConfigResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'ulid' => $this->resource->ulid,
            'program' => $this->resource->program,
            'name' => $this->resource->name,
            'employer_rate_percent' => $this->resource->employer_rate_percent,
            'employee_rate_percent' => $this->resource->employee_rate_percent,
            'wage_cap' => $this->resource->wage_cap,
            'employer_is_taxable_object' => (bool) $this->resource->employer_is_taxable_object,
            'employee_is_tax_deductible' => (bool) $this->resource->employee_is_tax_deductible,
            'effective_from' => $this->resource->effective_from->toDateString(),
            'effective_to' => $this->resource->effective_to?->toDateString(),
            'is_active' => (bool) $this->resource->is_active,
        ];
    }
}

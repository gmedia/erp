<?php

namespace App\Http\Resources\Hr;

use App\Models\EmployeeSalaryComponent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property EmployeeSalaryComponent $resource
 */
class EmployeeSalaryComponentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'ulid' => $this->resource->ulid,
            'employee_id' => $this->resource->employee_id,
            'payroll_component_id' => $this->resource->payroll_component_id,
            'amount' => $this->resource->amount,
            'effective_from' => $this->resource->effective_from->toDateString(),
            'effective_to' => $this->resource->effective_to?->toDateString(),
            'is_active' => (bool) $this->resource->is_active,
            'notes' => $this->resource->notes,
        ];
    }
}

<?php

namespace App\Http\Requests\Reports;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\DemandForecastReplenishmentRun;
use App\Services\Inventory\DemandForecastService;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Rule;

class CreateDemandForecastReplenishmentRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'target_type' => ['required', 'string', Rule::in(DemandForecastReplenishmentRun::TARGETS)],
            'branch_id' => ['bail', 'required', StrictPositiveInt::rule(), 'exists:branches,id'],
            'warehouse_id' => ['bail', 'nullable', StrictPositiveInt::rule(), 'exists:warehouses,id'],
            'department_id' => ['bail', 'nullable', StrictPositiveInt::rule(), 'exists:departments,id'],
            'supplier_ids' => ['nullable', 'array', 'max:50'],
            'supplier_ids.*' => ['bail', 'required', 'distinct', StrictPositiveInt::rule(), 'exists:suppliers,id'],
            'needed_by_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'idempotency_key' => ['nullable', 'string', 'max:191'],
            'horizon_days' => ['nullable', 'integer', Rule::in(DemandForecastService::HORIZONS)],
            'lookback_days' => ['nullable', 'integer', Rule::in(DemandForecastService::LOOKBACKS)],
            'min_qty' => ['nullable', 'numeric', 'min:0'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['bail', 'required', StrictPositiveInt::rule(), 'exists:products,id'],
            'items.*.unit_id' => ['bail', 'nullable', StrictPositiveInt::rule(), 'exists:units,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.notes' => ['nullable', 'string', 'max:2000'],
            'items.*.description' => ['nullable', 'string', 'max:500'],
            'items.*.target_unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.estimated_unit_price' => ['nullable', 'numeric', 'min:0'],
        ];
    }
}

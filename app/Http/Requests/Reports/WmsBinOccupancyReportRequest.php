<?php

namespace App\Http\Requests\Reports;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Wms\WarehouseLocationRequest;
use Illuminate\Validation\Rule;

/**
 * Filter laporan okupansi bin (T5C1-PR7, #1320).
 */
class WmsBinOccupancyReportRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'warehouse_zone_id' => ['nullable', 'integer', 'exists:warehouse_zones,id'],
            'bin_type' => ['nullable', Rule::in(WarehouseLocationRequest::BIN_TYPES)],
            'only_empty' => ['nullable', 'boolean'],
            'only_over_capacity' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ];
    }
}

<?php

namespace App\Http\Requests\AssetMaintenanceSchedules;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\AssetMaintenanceSchedule;
use Illuminate\Validation\Rule;

class IndexAssetMaintenanceScheduleRequest extends AuthorizedFormRequest
{
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'asset_id' => ['nullable', 'integer'],
            'branch_id' => ['nullable', 'integer'],
            'maintenance_type' => ['nullable', 'string', Rule::in(AssetMaintenanceSchedule::MAINTENANCE_TYPES)],
            'frequency' => ['nullable', 'string', Rule::in(AssetMaintenanceSchedule::FREQUENCIES)],
            'is_active' => ['nullable', 'string', Rule::in(['0', '1', 'true', 'false'])],
            'due_state' => ['nullable', 'string', Rule::in(['due', 'upcoming', 'inactive'])],
            'sort_by' => [
                'nullable',
                'string',
                Rule::in([
                    'id',
                    'title',
                    'maintenance_type',
                    'frequency',
                    'next_due_date',
                    'last_generated_for_date',
                    'estimated_cost',
                    'is_active',
                    'created_at',
                ]),
            ],
            'sort_direction' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}

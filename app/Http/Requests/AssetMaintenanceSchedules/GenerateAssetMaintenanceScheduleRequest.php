<?php

namespace App\Http\Requests\AssetMaintenanceSchedules;

use App\Http\Requests\AuthorizedFormRequest;

class GenerateAssetMaintenanceScheduleRequest extends AuthorizedFormRequest
{
    public function rules(): array
    {
        return [
            'date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }
}

<?php

namespace App\Http\Requests\VehicleDrivers;

use App\Http\Requests\AuthorizedFormRequest;
use Illuminate\Validation\Rule;

class StoreVehicleDriverRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // `integer` wajib: tanpa itu "05" lolos `exists` tetapi tidak dikenali pemeriksaan perusahaan di controller.
            'employee_id' => ['required', 'integer', 'exists:employees,id', Rule::unique('vehicle_drivers', 'employee_id')],
            'license_number' => ['nullable', 'string', 'max:100'],
            'license_type' => ['nullable', 'string', 'max:10'],
            'license_expiry' => ['nullable', 'date', 'after:today'],
            'is_active' => ['boolean'],
        ];
    }
}

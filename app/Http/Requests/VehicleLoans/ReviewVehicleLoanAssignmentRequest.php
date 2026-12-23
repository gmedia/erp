<?php

namespace App\Http\Requests\VehicleLoans;

use App\Http\Requests\AuthorizedFormRequest;

class ReviewVehicleLoanAssignmentRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // `integer` wajib: tanpa itu "05" lolos `exists` tetapi tidak dikenali pemeriksaan perusahaan di controller.
            'driver_id' => ['nullable', 'integer', 'exists:vehicle_drivers,id'],
            'vehicle_unit_id' => ['nullable', 'integer', 'exists:vehicle_units,id'],
            'review_notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}

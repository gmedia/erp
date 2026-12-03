<?php

namespace App\Http\Requests\VehicleLoans;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\VehicleLoans\Concerns\ValidatesVehiclePhotos;

class StoreVehicleLoanReturnRequest extends AuthorizedFormRequest
{
    use ValidatesVehiclePhotos;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'handover_photo' => $this->vehiclePhotoRules(),
            'condition_photo' => $this->vehiclePhotoRules(),
            'incident' => ['required', 'boolean'],
            'incident_note' => ['required_if:incident,true', 'nullable', 'string', 'max:2000'],
            'odometer_start' => ['nullable', 'integer', 'min:0'],
            'odometer_end' => ['nullable', 'integer', 'min:0', 'gte:odometer_start'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->vehiclePhotoMessages(['handover_photo', 'condition_photo']);
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'handover_photo' => __('vehicle_loan.attribute.handover_photo'),
            'condition_photo' => __('vehicle_loan.attribute.condition_photo'),
        ];
    }
}

<?php

namespace App\Http\Requests\VehicleLoans;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\VehicleLoans\Concerns\ValidatesVehiclePhotos;

class StoreVehicleLoanPickupRequest extends AuthorizedFormRequest
{
    use ValidatesVehiclePhotos;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'photo_mode' => ['required', 'in:without_driver,with_driver'],
            'selfie_photo' => $this->vehiclePhotoRules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->vehiclePhotoMessages(['selfie_photo']);
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'selfie_photo' => __('vehicle_loan.attribute.selfie_photo'),
        ];
    }
}

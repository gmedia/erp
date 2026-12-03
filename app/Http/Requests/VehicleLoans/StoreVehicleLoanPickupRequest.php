<?php

namespace App\Http\Requests\VehicleLoans;

use App\Http\Requests\AuthorizedFormRequest;

class StoreVehicleLoanPickupRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'photo_mode' => ['required', 'in:without_driver,with_driver'],
            'selfie_photo' => ['required', 'file', 'mimes:jpg,jpeg,png', 'max:20480'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'selfie_photo' => __('validation.attributes.selfie_photo'),
        ];
    }
}

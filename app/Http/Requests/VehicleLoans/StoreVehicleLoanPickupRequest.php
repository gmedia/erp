<?php

namespace App\Http\Requests\VehicleLoans;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Uploads\UploadTokenRule;

class StoreVehicleLoanPickupRequest extends AuthorizedFormRequest
{
    /**
     * Foto dikirim sebagai token chunk upload (#826), bukan berkas multipart.
     * Token dipindah ke folder permanen di dalam transaksi pickup
     * (lihat StoreVehicleLoanPickupAction).
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'photo_mode' => ['required', 'in:without_driver,with_driver'],
            'selfie_upload_id' => ['required', 'string', new UploadTokenRule('vehicle_loan_selfie')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'selfie_upload_id' => __('vehicle_loan.attribute.selfie_photo'),
        ];
    }
}

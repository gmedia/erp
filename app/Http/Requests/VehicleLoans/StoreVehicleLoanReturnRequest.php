<?php

namespace App\Http\Requests\VehicleLoans;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Uploads\UploadTokenRule;

class StoreVehicleLoanReturnRequest extends AuthorizedFormRequest
{
    /**
     * Foto dikirim sebagai token chunk upload (#826), bukan berkas multipart.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'handover_upload_id' => ['required', 'string', new UploadTokenRule('vehicle_loan_handover_photo')],
            'condition_upload_id' => ['required', 'string', new UploadTokenRule('vehicle_loan_condition_photo')],
            'incident' => ['required', 'boolean'],
            'incident_note' => ['required_if:incident,true', 'nullable', 'string', 'max:2000'],
            'odometer_start' => ['nullable', 'integer', 'min:0'],
            'odometer_end' => ['nullable', 'integer', 'min:0', 'gte:odometer_start'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'handover_upload_id' => __('vehicle_loan.attribute.handover_photo'),
            'condition_upload_id' => __('vehicle_loan.attribute.condition_photo'),
        ];
    }
}

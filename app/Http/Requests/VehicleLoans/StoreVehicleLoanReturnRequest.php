<?php

namespace App\Http\Requests\VehicleLoans;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\VehicleLoanPickup;
use App\Models\VehicleLoanReturn;
use App\Support\Uploads\UploadTokenRule;
use Illuminate\Validation\Validator;

class StoreVehicleLoanReturnRequest extends AuthorizedFormRequest
{
    /**
     * Foto dikirim sebagai token chunk upload (#826), bukan berkas multipart.
     *
     * Form pengembalian hanya mengirim odometer_end. Acuan odometer adalah
     * pengembalian terakhir kendaraan yang sama (#848), bukan field request.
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
            'odometer_end' => ['nullable', 'integer', 'min:0'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $odometerEnd = $this->input('odometer_end');

                if ($odometerEnd === null || $odometerEnd === '' || $validator->errors()->has('odometer_end')) {
                    return;
                }

                $reference = $this->lastOdometerReading();

                if ($reference !== null && (int) $odometerEnd < $reference) {
                    $validator->errors()->add(
                        'odometer_end',
                        __('vehicle_loan.odometer_end_below_last_return', ['odometer' => number_format($reference, 0, ',', '.')]),
                    );
                }
            },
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

    /**
     * Odometer acuan: odometer_end pengembalian terakhir kendaraan yang sama
     * (fallback odometer_start bila odometer_end kosong). Null bila belum ada.
     */
    private function lastOdometerReading(): ?int
    {
        $pickup = $this->route('vehicle_loan_pickup');

        if (! $pickup instanceof VehicleLoanPickup) {
            return null;
        }

        $vehicleUnitId = $pickup->loan->vehicle_unit_id;

        if ($vehicleUnitId === null) {
            return null;
        }

        $last = VehicleLoanReturn::query()
            ->whereHas('loan', fn ($query) => $query->where('vehicle_unit_id', $vehicleUnitId))
            ->orderByDesc('returned_at')
            ->orderByDesc('id')
            ->first(['odometer_start', 'odometer_end']);

        if ($last === null) {
            return null;
        }

        $reading = $last->odometer_end ?? $last->odometer_start;

        return $reading === null ? null : (int) $reading;
    }
}

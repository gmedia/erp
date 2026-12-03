<?php

namespace App\Actions\VehicleLoans;

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Models\ChunkedUpload;
use App\Models\VehicleLoanPickup;
use App\Models\VehicleLoanReturn;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class StoreVehicleLoanReturnAction
{
    public function __construct(private readonly PromoteChunkedUploadAction $promote) {}

    /**
     * Kedua token foto dipindah ke folder permanen DI DALAM transaksi ini. Jika
     * transaksi gagal, token tetap belum terpakai dan tidak ada berkas permanen
     * yang tertinggal (#826).
     *
     * @param  array<string, mixed>  $data
     */
    public function execute(VehicleLoanPickup $pickup, array $data): VehicleLoanReturn
    {
        return DB::transaction(function () use ($pickup, $data) {
            if ($pickup->key_handover_at === null) {
                throw new InvalidArgumentException('Key has not been handed over by security.');
            }

            if ($pickup->returnRecord) {
                throw new InvalidArgumentException('Return has already been submitted.');
            }

            $handoverName = $this->originalName($data['handover_upload_id']);
            $conditionName = $this->originalName($data['condition_upload_id']);
            $handoverPath = $this->promote->execute($data['handover_upload_id'], 'vehicle_loan_handover_photo');
            $conditionPath = $this->promote->execute($data['condition_upload_id'], 'vehicle_loan_condition_photo');

            $return = VehicleLoanReturn::create([
                'pickup_id' => $pickup->id,
                'vehicle_loan_id' => $pickup->vehicle_loan_id,
                'returner_id' => Auth::id(),
                'handover_photo_path' => $handoverPath,
                'handover_photo_name' => $handoverName,
                'condition_photo_path' => $conditionPath,
                'condition_photo_name' => $conditionName,
                'incident' => $data['incident'] ?? false,
                'incident_note' => $data['incident_note'] ?? null,
                'odometer_start' => $data['odometer_start'] ?? null,
                'odometer_end' => $data['odometer_end'] ?? null,
                'returned_at' => now(),
            ]);

            $pickup->loan->update(['status' => 'returned']);

            return $return;
        });
    }

    private function originalName(string $uploadId): string
    {
        return (string) ChunkedUpload::query()->whereKey($uploadId)->value('original_name');
    }
}

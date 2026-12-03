<?php

namespace App\Actions\VehicleLoans;

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Models\ChunkedUpload;
use App\Models\VehicleLoan;
use App\Models\VehicleLoanPickup;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class StoreVehicleLoanPickupAction
{
    public function __construct(private readonly PromoteChunkedUploadAction $promote) {}

    /**
     * Token foto (`selfie_upload_id`) dipindah ke folder permanen DI DALAM transaksi
     * ini. Jika transaksi gagal (mis. pickup ganda), token tetap belum terpakai dan
     * berkas tidak dipindah permanen (#826).
     *
     * @param  array<string, mixed>  $data
     */
    public function execute(VehicleLoan $loan, array $data): VehicleLoanPickup
    {
        return DB::transaction(function () use ($loan, $data) {
            if ($loan->status !== 'approved') {
                throw new InvalidArgumentException('Only approved loans can be picked up.');
            }

            if ($loan->pickup) {
                throw new InvalidArgumentException('Pickup has already been submitted.');
            }

            $selfieName = $this->originalName($data['selfie_upload_id']);
            $selfiePath = $this->promote->execute($data['selfie_upload_id'], 'vehicle_loan_selfie');

            $pickup = VehicleLoanPickup::create([
                'vehicle_loan_id' => $loan->id,
                'requester_id' => Auth::id(),
                'photo_mode' => $data['photo_mode'],
                'selfie_photo_path' => $selfiePath,
                'selfie_photo_name' => $selfieName,
                'driver_snapshot_id' => $loan->driver_id,
                'unit_snapshot_id' => $loan->vehicle_unit_id,
                'picked_at' => now(),
            ]);

            $loan->update(['status' => 'pickup_done']);

            return $pickup;
        });
    }

    private function originalName(string $uploadId): string
    {
        return (string) ChunkedUpload::query()->whereKey($uploadId)->value('original_name');
    }
}

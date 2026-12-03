<?php

namespace App\Http\Requests\VehicleLoans\Concerns;

/**
 * Aturan foto peminjaman kendaraan. Batas ukuran berasal dari
 * config('vehicle_loan.photo_max_mb') agar rule, pesan, dan action selalu sama.
 */
trait ValidatesVehiclePhotos
{
    /**
     * @return array<int, string>
     */
    protected function vehiclePhotoRules(): array
    {
        return ['required', 'file', 'mimes:jpg,jpeg,png', 'max:' . $this->vehiclePhotoMaxKilobytes()];
    }

    /**
     * @param  array<int, string>  $attributes
     * @return array<string, string>
     */
    protected function vehiclePhotoMessages(array $attributes): array
    {
        $messages = [];

        foreach ($attributes as $attribute) {
            $messages["{$attribute}.max"] = __('vehicle_loan.photo_max', [
                'mb' => $this->vehiclePhotoMaxMegabytes(),
            ]);
        }

        return $messages;
    }

    protected function vehiclePhotoMaxMegabytes(): int
    {
        return (int) config('vehicle_loan.photo_max_mb');
    }

    protected function vehiclePhotoMaxKilobytes(): int
    {
        return $this->vehiclePhotoMaxMegabytes() * 1024;
    }
}

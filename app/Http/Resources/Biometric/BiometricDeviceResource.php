<?php

namespace App\Http\Resources\Biometric;

use App\Models\BiometricDevice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Perangkat biometrik (T6D-PR7, #1397). `token_hash` tidak pernah dikirim; token plaintext hanya ada di
 * respons pembuatan (lihat controller). `ulid` adalah kunci URL publik (Rule 10).
 *
 * @property BiometricDevice $resource
 *
 * @mixin BiometricDevice
 */
class BiometricDeviceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $device = $this->resource;

        return [
            'id' => $device->id,
            'ulid' => $device->ulid,
            'company_id' => $device->company_id,
            'branch_id' => $device->branch_id,
            'name' => $device->name,
            'serial_number' => $device->serial_number,
            'is_active' => (bool) $device->is_active,
            'last_seen_at' => $device->last_seen_at?->toIso8601String(),
            'created_at' => $device->created_at?->toIso8601String(),
            'updated_at' => $device->updated_at?->toIso8601String(),
        ];
    }
}

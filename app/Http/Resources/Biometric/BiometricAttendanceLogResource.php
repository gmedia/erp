<?php

namespace App\Http\Resources\Biometric;

use App\Models\BiometricAttendanceLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Log punch biometrik (T6D-PR7, #1397). Tidak memuat template biometrik; `raw_payload` hanya payload audit perangkat.
 *
 * @property BiometricAttendanceLog $resource
 *
 * @mixin BiometricAttendanceLog
 */
class BiometricAttendanceLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $log = $this->resource;

        return [
            'id' => $log->id,
            'ulid' => $log->ulid,
            'company_id' => $log->company_id,
            'biometric_device_id' => $log->biometric_device_id,
            'employee_id' => $log->employee_id,
            'employee_code' => $log->employee_code,
            'punched_at' => $log->punched_at->toIso8601String(),
            'direction' => $log->direction,
            'attendance_record_id' => $log->attendance_record_id,
            'processed_at' => $log->processed_at?->toIso8601String(),
            'error_code' => $log->error_code,
            'raw_payload' => $log->raw_payload,
        ];
    }
}

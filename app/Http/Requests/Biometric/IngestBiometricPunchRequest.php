<?php

namespace App\Http\Requests\Biometric;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Payload punch dari perangkat biometrik (T6D-PR7, #1397). Hanya identifier karyawan, waktu, dan arah.
 * Field template/fingerprint/face ditolak (`prohibited`) agar sistem tidak pernah menerima data biometrik.
 */
class IngestBiometricPunchRequest extends FormRequest
{
    /**
     * Otorisasi dilakukan oleh token perangkat di controller (bukan permission user).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'employee_code' => ['required', 'string', 'max:40'],
            'punched_at' => ['required', 'date'],
            'direction' => ['nullable', 'string', 'in:in,out,check_in,check_out,checkin,checkout,0,1'],
            'template' => ['prohibited'],
            'fingerprint' => ['prohibited'],
            'face' => ['prohibited'],
            'biometric_template' => ['prohibited'],
        ];
    }
}

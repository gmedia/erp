<?php

namespace App\Http\Requests\Biometric;

use App\Exceptions\ApiErrorException;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Payload punch dari perangkat biometrik (T6D-PR7, #1397; whitelist #1405).
 *
 * - Hanya kunci di {@see self::RAW_PAYLOAD_WHITELIST} yang boleh disimpan sebagai `raw_payload`. Kunci lain
 *   (termasuk template/face/image/fingerprint/photo atau blob apa pun) dibuang di controller sebelum persist.
 * - Badan request dibatasi {@see self::MAX_BODY_BYTES}. Melebihi batas = 422 `biometric.payload_too_large`.
 * - Field template/fingerprint/face/image/photo ditolak (`prohibited`) agar sistem tidak pernah menerima data biometrik.
 */
class IngestBiometricPunchRequest extends FormRequest
{
    /**
     * Kunci `raw_payload` yang diizinkan. Satu-satunya sumber kebenaran untuk audit payload.
     *
     * @var list<string>
     */
    public const RAW_PAYLOAD_WHITELIST = [
        'device_serial',
        'employee_code',
        'punched_at',
        'direction',
        'verify_mode',
        'work_code',
        'status',
    ];

    /**
     * Batas ukuran badan request mentah (4 KB).
     */
    public const MAX_BODY_BYTES = 4096;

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
            'device_serial' => ['nullable', 'string', 'max:64'],
            'verify_mode' => ['nullable', 'string', 'max:32'],
            'work_code' => ['nullable', 'string', 'max:32'],
            'status' => ['nullable', 'string', 'max:32'],
            'template' => ['prohibited'],
            'fingerprint' => ['prohibited'],
            'face' => ['prohibited'],
            'image' => ['prohibited'],
            'photo' => ['prohibited'],
            'biometric_template' => ['prohibited'],
        ];
    }

    /**
     * Tolak badan terlalu besar sebelum validasi berjalan (mencegah penyimpanan blob besar).
     *
     * @throws ApiErrorException
     */
    protected function prepareForValidation(): void
    {
        if (strlen((string) $this->getContent()) > self::MAX_BODY_BYTES) {
            throw ApiErrorException::translated(422, 'biometric.payload_too_large', 'biometric.payload_too_large');
        }
    }
}

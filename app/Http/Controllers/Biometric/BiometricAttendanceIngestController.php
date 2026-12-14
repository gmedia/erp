<?php

namespace App\Http\Controllers\Biometric;

use App\Actions\Hr\IngestBiometricPunchAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Biometric\IngestBiometricPunchRequest;
use App\Http\Resources\Biometric\BiometricAttendanceLogResource;
use App\Models\BiometricDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;

/**
 * Ingest punch dari perangkat biometrik (T6D-PR7, #1397). Diautentikasi token perangkat (middleware
 * `biometric.device`), bukan permission user. Punch duplikat mengembalikan log yang sama (idempoten).
 */
class BiometricAttendanceIngestController extends Controller
{
    public function __construct(private readonly IngestBiometricPunchAction $action) {}

    public function store(IngestBiometricPunchRequest $request): JsonResponse
    {
        /** @var BiometricDevice $device */
        $device = $request->attributes->get('biometric_device');

        $validated = $request->validated();

        // Whitelist (#1405): hanya kunci yang diizinkan yang boleh masuk `raw_payload`. Kunci lain dibuang di sini,
        // sebelum persist, sehingga template/face/image/fingerprint/photo atau blob apa pun tidak pernah tersimpan.
        $rawPayload = Arr::only($request->all(), IngestBiometricPunchRequest::RAW_PAYLOAD_WHITELIST);

        $result = $this->action->execute(
            $device,
            [
                'employee_code' => (string) $validated['employee_code'],
                'punched_at' => (string) $validated['punched_at'],
                'direction' => $validated['direction'] ?? null,
            ],
            $rawPayload,
        );

        return (new BiometricAttendanceLogResource($result['log']))
            ->response()
            ->setStatusCode($result['created'] ? 201 : 200);
    }
}

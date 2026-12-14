<?php

namespace App\Http\Controllers\Biometric;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Biometric\SaveBiometricDeviceRequest;
use App\Http\Resources\Biometric\BiometricDeviceResource;
use App\Models\BiometricDevice;
use App\Support\Biometric\BiometricDeviceToken;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Manajemen perangkat absensi biometrik (T6D-PR7, #1397). Semua record dikunci ke perusahaan aktif
 * (404 bila milik perusahaan lain) dan cabang pengguna. Token perangkat hanya ditampilkan sekali saat dibuat.
 */
class BiometricDeviceController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $allowedBranchId = $this->resolveBranchScope(null);

        $devices = BiometricDevice::query()
            ->where('company_id', $companyId)
            ->when($allowedBranchId !== null, fn (Builder $query) => $query->where('branch_id', $allowedBranchId))
            ->orderBy('name')
            ->paginate(min(max((int) $request->query('per_page', 15), 1), 100));

        return BiometricDeviceResource::collection($devices)->response();
    }

    public function store(SaveBiometricDeviceRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $this->stampActiveCompany($request, $validated);
        $this->abortUnlessBranchInActiveCompany($request, isset($validated['branch_id']) ? (int) $validated['branch_id'] : null);

        $token = BiometricDeviceToken::generate();
        $validated['token_hash'] = BiometricDeviceToken::hash($token);
        $validated['is_active'] = $validated['is_active'] ?? true;

        $device = BiometricDevice::query()->create($validated);

        // Token plaintext hanya dikembalikan sekali di sini; server hanya menyimpan hash-nya.
        return (new BiometricDeviceResource($device->refresh()))
            ->additional(['device_token' => $token])
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, BiometricDevice $biometricDevice): JsonResponse
    {
        $this->ensureRecordAccessible($request, $biometricDevice);

        return (new BiometricDeviceResource($biometricDevice))->response();
    }

    public function update(SaveBiometricDeviceRequest $request, BiometricDevice $biometricDevice): JsonResponse
    {
        $this->ensureRecordAccessible($request, $biometricDevice);

        $validated = $request->validated();
        $this->abortUnlessBranchInActiveCompany($request, isset($validated['branch_id']) ? (int) $validated['branch_id'] : null);

        $biometricDevice->update($validated);

        return (new BiometricDeviceResource($biometricDevice->refresh()))->response();
    }

    public function destroy(Request $request, BiometricDevice $biometricDevice): JsonResponse
    {
        $this->ensureRecordAccessible($request, $biometricDevice);

        if ($biometricDevice->logs()->exists()) {
            throw ApiErrorException::translated(422, 'biometric.device_in_use', 'biometric.device_in_use');
        }

        $biometricDevice->delete();

        return response()->json(null, 204);
    }

    /**
     * Record route-bound milik perusahaan lain -> 404 seragam (anti-oracle), cabang di luar scope pengguna -> 404.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    private function ensureRecordAccessible(Request $request, BiometricDevice $device): void
    {
        if ((int) $device->company_id !== $this->activeCompanyId($request)) {
            abort(404);
        }

        $allowedBranchId = $this->resolveBranchScope(null);

        if ($allowedBranchId !== null && $device->branch_id !== null && (int) $device->branch_id !== $allowedBranchId) {
            abort(404);
        }
    }
}

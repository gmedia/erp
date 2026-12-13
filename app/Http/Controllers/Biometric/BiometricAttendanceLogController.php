<?php

namespace App\Http\Controllers\Biometric;

use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Resources\Biometric\BiometricAttendanceLogResource;
use App\Models\BiometricAttendanceLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Daftar log punch biometrik (T6D-PR7, #1397). Dibatasi ke perusahaan aktif dan cabang perangkat yang
 * boleh dilihat pengguna. Log tidak memuat template biometrik.
 */
class BiometricAttendanceLogController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $allowedBranchId = $this->resolveBranchScope(null);

        $logs = BiometricAttendanceLog::query()
            ->where('company_id', $companyId)
            ->when($allowedBranchId !== null, fn (Builder $query) => $query->whereHas(
                'device',
                fn (Builder $device) => $device->where('branch_id', $allowedBranchId),
            ))
            ->when($request->query('biometric_device_id'), function (Builder $query, mixed $deviceId): void {
                // Filter perangkat memakai ULID publik (Rule 10); id numerik tidak diterima.
                $query->whereHas('device', fn (Builder $device) => $device->where('ulid', (string) $deviceId));
            })
            ->when($request->query('error_code'), fn (Builder $query, mixed $code) => $query->where('error_code', (string) $code))
            ->when($request->query('date_from'), fn (Builder $query, mixed $from) => $query->where('punched_at', '>=', (string) $from))
            ->when($request->query('date_to'), fn (Builder $query, mixed $to) => $query->where('punched_at', '<=', (string) $to))
            ->orderByDesc('punched_at')
            ->paginate(min(max((int) $request->query('per_page', 15), 1), 100));

        return BiometricAttendanceLogResource::collection($logs)->response();
    }
}

<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Hr\StorePublicHolidayRequest;
use App\Http\Requests\Hr\UpdatePublicHolidayRequest;
use App\Http\Resources\Hr\PublicHolidayResource;
use App\Models\PublicHoliday;
use App\Support\Company\CompanyQueryScope;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PublicHolidayController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    /**
     * Hanya payload yang diperiksa di sini. Libur nasional tersimpan di perusahaan default tetapi berlaku untuk
     * semua perusahaan, jadi record diperiksa lewat cabangnya, bukan lewat `company_id`.
     *
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return [[
            'middleware' => function (Request $request, Closure $next): Response {
                if (! $request->isMethodSafe()) {
                    $this->ensurePayloadInCompanyScope($request, $request->all());
                }

                return $next($request);
            },
            'options' => [],
        ]];
    }

    public function index(Request $request): JsonResponse
    {
        $allowedBranchId = $this->resolveBranchScope(null);
        $companyId = $this->activeCompanyId($request);
        $year = is_numeric($request->query('year')) ? (int) $request->query('year') : null;
        $search = $request->query('search');
        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);

        $query = PublicHoliday::query()->with('branch')
            ->when($year !== null, fn ($q) => $q->whereYear('holiday_date', $year))
            ->when(is_string($search) && $search !== '', fn ($q) => $q->where('name', 'like', "%{$search}%"))
            // Libur nasional (branch_id null) berlaku untuk semua cabang dan perusahaan.
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhereHas('branch', function ($branch) use ($allowedBranchId, $companyId) {
                CompanyQueryScope::apply($branch, $companyId);
                $branch->when($allowedBranchId !== null, fn ($own) => $own->whereKey($allowedBranchId));
            }))
            ->orderBy('holiday_date');

        return PublicHolidayResource::collection($query->paginate($perPage))->response();
    }

    public function show(PublicHoliday $publicHoliday): JsonResponse
    {
        $this->abortUnlessHolidayVisible($publicHoliday);

        return (new PublicHolidayResource($publicHoliday->load('branch')))->response();
    }

    public function store(StorePublicHolidayRequest $request): JsonResponse
    {
        $validated = $this->normalizeHolidayPayload($request->validated());
        $validated['branch_id'] = $validated['branch_id'] ?? null;
        $validated['is_national'] = $validated['branch_id'] === null;
        $this->ensureHolidayBranchWritable($validated['branch_id'], $this->resolveBranchScope(null));

        if ($validated['branch_id'] !== null) {
            $validated['company_id'] = $this->activeCompanyId($request);
        }

        $holiday = PublicHoliday::query()->create($validated);

        return response()->json([
            'message' => __('hr.public_holiday_created'),
            'data' => new PublicHolidayResource($holiday->load('branch')),
        ], 201);
    }

    public function update(UpdatePublicHolidayRequest $request, PublicHoliday $publicHoliday): JsonResponse
    {
        $allowedBranchId = $this->resolveBranchScope(null);
        $this->abortUnlessHolidayWritable($publicHoliday, $allowedBranchId);

        $validated = $this->normalizeHolidayPayload($request->validated());
        if (array_key_exists('branch_id', $validated)) {
            $this->ensureHolidayBranchWritable($validated['branch_id'], $allowedBranchId);
        }

        $effectiveBranchId = array_key_exists('branch_id', $validated) ? $validated['branch_id'] : $publicHoliday->branch_id;
        $validated['is_national'] = $effectiveBranchId === null;

        if ($effectiveBranchId !== null) {
            $validated['company_id'] = $this->activeCompanyId($request);
        }

        $publicHoliday->update($validated);

        return response()->json([
            'message' => __('hr.public_holiday_updated'),
            'data' => new PublicHolidayResource($publicHoliday->refresh()->load('branch')),
        ]);
    }

    public function destroy(PublicHoliday $publicHoliday): JsonResponse
    {
        $this->abortUnlessHolidayWritable($publicHoliday, $this->resolveBranchScope(null));

        $publicHoliday->delete();

        return response()->json(['message' => __('hr.public_holiday_deleted')]);
    }

    /**
     * Pengguna ber-scope hanya boleh menulis libur di cabangnya sendiri.
     * `null` (libur nasional) dan cabang lain ditolak 403 — seperti ProductPriceController.
     *
     * @throws AuthorizationException
     */
    private function ensureHolidayBranchWritable(?int $targetBranchId, ?int $allowedBranchId): void
    {
        if ($allowedBranchId !== null && $targetBranchId !== $allowedBranchId) {
            throw new AuthorizationException;
        }
    }

    /**
     * Kolom NOT NULL ber-default (source/is_national/is_cuti_bersama) tidak boleh diisi `null` eksplisit.
     * `is_national` diturunkan di server dari branch_id agar klien tidak bisa memalsukannya.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function normalizeHolidayPayload(array $validated): array
    {
        if (array_key_exists('is_cuti_bersama', $validated) && $validated['is_cuti_bersama'] === null) {
            unset($validated['is_cuti_bersama']);
        }

        // is_national dari klien selalu diabaikan; diturunkan di store()/update().
        unset($validated['is_national']);

        return $validated;
    }

    /**
     * Libur nasional (branch_id null) terlihat oleh semua cabang; libur cabang hanya oleh cabangnya.
     */
    private function abortUnlessHolidayVisible(PublicHoliday $publicHoliday): void
    {
        if ($publicHoliday->branch_id === null) {
            return;
        }

        $this->abortUnlessBranchInScope($publicHoliday->branch_id);
    }

    /**
     * Ubah/hapus libur nasional hanya untuk pengguna tanpa batasan cabang (view_all_branches).
     */
    private function abortUnlessHolidayWritable(PublicHoliday $publicHoliday, ?int $allowedBranchId): void
    {
        if ($publicHoliday->branch_id === null) {
            if ($allowedBranchId !== null) {
                abort(404);
            }

            return;
        }

        $this->abortUnlessBranchInScope($publicHoliday->branch_id);
    }
}

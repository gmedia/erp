<?php

namespace App\Http\Controllers\ShiftScheduling;

use App\Actions\ShiftScheduling\GenerateShiftRotationsAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\ShiftScheduling\GenerateShiftRotationsRequest;
use App\Models\ShiftPattern;
use App\Models\ShiftRotation;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Penugasan pola rotasi ke karyawan (T6D-PR5, #1395). Permission: shift_schedule.rotation.*.
 */
class ShiftRotationController extends Controller
{
    use ResolvesCompanyScope;

    public function __construct(private readonly GenerateShiftRotationsAction $generate) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);

        $items = ShiftRotation::query()
            ->with(['pattern:id,ulid,name', 'employee:id,name'])
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $this->activeCompanyId($request)))
            ->orderByDesc('start_date')
            ->paginate($perPage);

        return response()->json($items);
    }

    public function show(ShiftRotation $shiftRotation): JsonResponse
    {
        return response()->json(['data' => $shiftRotation->load(['pattern:id,ulid,name', 'employee:id,name'])]);
    }

    public function generate(GenerateShiftRotationsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $pattern = ShiftPattern::query()->where('ulid', $validated['shift_pattern_id'])->first();

        // Pola milik perusahaan lain / tidak ada = 404 seragam (tidak membocorkan keberadaan).
        // Pola legacy tanpa company_id dianggap milik perusahaan default (konsisten dengan CompanyQueryScope).
        if ($pattern === null) {
            abort(404);
        }

        $patternCompanyId = $pattern->company_id ?? app(CompanyScopeResolver::class)->defaultCompanyId();

        if ((int) $patternCompanyId !== $this->activeCompanyId($request)) {
            abort(404);
        }

        $result = $this->generate->execute(
            $pattern,
            array_map('intval', $validated['employee_ids']),
            Carbon::parse($validated['start_date']),
            isset($validated['end_date']) ? Carbon::parse($validated['end_date']) : null,
        );

        return response()->json([
            'message' => __('shift_scheduling.rotations_generated'),
            'data' => [
                'created' => $result['created'],
                'skipped' => $result['skipped'],
            ],
        ], 201);
    }

    public function destroy(ShiftRotation $shiftRotation): JsonResponse
    {
        return $this->destroyModel($shiftRotation);
    }

    /**
     * Rotasi milik perusahaan lain disembunyikan (404), bukan 403.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }
}

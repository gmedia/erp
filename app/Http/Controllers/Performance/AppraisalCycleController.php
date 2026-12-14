<?php

namespace App\Http\Controllers\Performance;

use App\Actions\Performance\ComputeAppraisalScoreAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Performance\SaveAppraisalCycleRequest;
use App\Http\Resources\Performance\AppraisalCycleResource;
use App\Models\AppraisalCycle;
use App\Models\KpiIndicator;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Siklus penilaian kinerja (T6D-PR3, #1393). URL publik memakai `ulid` (Rule 10).
 *
 * Anti-IDOR: siklus milik perusahaan lain ditolak (403/404 seragam via ResolvesCompanyScope)
 * sebelum validasi. Siklus `closed` tidak dapat diubah atau dihapus. Aktivasi memeriksa total
 * bobot KPI aktif tepat 100 (422 `performance.weight_sum_invalid`).
 */
class AppraisalCycleController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function __construct(private readonly ComputeAppraisalScoreAction $scoring) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);

        $cycles = AppraisalCycle::query()
            ->tap(fn (Builder $q) => CompanyQueryScope::apply($q, $this->activeCompanyId($request)))
            ->when($scopedBranchId !== null, fn (Builder $q) => $q->where('branch_id', $scopedBranchId))
            ->orderByDesc('period_start')
            ->orderByDesc('id')
            ->paginate($perPage);

        return AppraisalCycleResource::collection($cycles)->response();
    }

    public function show(Request $request, AppraisalCycle $appraisalCycle): JsonResponse
    {
        $this->abortUnlessBranchInScope($appraisalCycle->branch_id);

        return (new AppraisalCycleResource($appraisalCycle))->response();
    }

    public function store(SaveAppraisalCycleRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $companyId = $this->stampActiveCompany($request, $validated);
        $this->enforceBranchOnStore($validated);
        $this->assertUniqueCycle($companyId, $validated['name'], $validated['period_start']);

        $cycle = AppraisalCycle::query()->create($validated + ['status' => AppraisalCycle::STATUS_DRAFT]);

        return (new AppraisalCycleResource($cycle->refresh()))->response()->setStatusCode(201);
    }

    public function update(SaveAppraisalCycleRequest $request, AppraisalCycle $appraisalCycle): JsonResponse
    {
        $this->abortUnlessBranchInScope($appraisalCycle->branch_id);
        $this->assertNotClosed($appraisalCycle);

        $validated = $request->validated();
        $this->stripBranchIfScoped($validated);

        $name = $validated['name'] ?? $appraisalCycle->name;
        $periodStart = $validated['period_start'] ?? $appraisalCycle->period_start->toDateString();
        $this->assertUniqueCycle((int) $appraisalCycle->company_id, $name, $periodStart, $appraisalCycle->id);

        $appraisalCycle->update($validated);

        return (new AppraisalCycleResource($appraisalCycle->refresh()))->response();
    }

    public function destroy(Request $request, AppraisalCycle $appraisalCycle): JsonResponse
    {
        $this->abortUnlessBranchInScope($appraisalCycle->branch_id);

        return DB::transaction(function () use ($appraisalCycle): JsonResponse {
            /** @var AppraisalCycle $locked */
            $locked = AppraisalCycle::query()->whereKey($appraisalCycle->id)->lockForUpdate()->firstOrFail();

            if ($locked->appraisals()->exists()) {
                throw ApiErrorException::translated(422, 'performance.cycle_in_use', 'performance.cycle_in_use');
            }

            return $this->destroyModel($locked);
        });
    }

    /**
     * Aktivasi siklus (draft -> active). Total bobot KPI aktif perusahaan wajib tepat 100.
     */
    public function activate(Request $request, AppraisalCycle $appraisalCycle): JsonResponse
    {
        $this->abortUnlessBranchInScope($appraisalCycle->branch_id);

        return DB::transaction(function () use ($appraisalCycle): JsonResponse {
            /** @var AppraisalCycle $locked */
            $locked = AppraisalCycle::query()->whereKey($appraisalCycle->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== AppraisalCycle::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'performance.cycle_not_draft', 'performance.cycle_not_draft');
            }

            $weights = KpiIndicator::query()
                ->where('company_id', $locked->company_id)
                ->where('is_active', true)
                ->pluck('weight');

            $this->scoring->assertWeightsSumTo100($weights);

            $locked->update(['status' => AppraisalCycle::STATUS_ACTIVE]);

            return (new AppraisalCycleResource($locked->refresh()))->response();
        });
    }

    /**
     * Penutupan siklus (active -> closed). Setelah ditutup, siklus dan penilaiannya bersifat tetap.
     */
    public function close(Request $request, AppraisalCycle $appraisalCycle): JsonResponse
    {
        $this->abortUnlessBranchInScope($appraisalCycle->branch_id);

        return DB::transaction(function () use ($appraisalCycle): JsonResponse {
            /** @var AppraisalCycle $locked */
            $locked = AppraisalCycle::query()->whereKey($appraisalCycle->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== AppraisalCycle::STATUS_ACTIVE) {
                throw ApiErrorException::translated(422, 'performance.cycle_not_active', 'performance.cycle_not_active');
            }

            $locked->update(['status' => AppraisalCycle::STATUS_CLOSED, 'closed_at' => now()]);

            return (new AppraisalCycleResource($locked->refresh()))->response();
        });
    }

    private function assertNotClosed(AppraisalCycle $cycle): void
    {
        if ($cycle->isClosed()) {
            throw ApiErrorException::translated(422, 'performance.cycle_closed', 'performance.cycle_closed');
        }
    }

    /**
     * Keunikan `(company_id, name, period_start)` dicek terhadap perusahaan aktif (422 seragam).
     */
    private function assertUniqueCycle(int $companyId, string $name, string $periodStart, ?int $ignoreId = null): void
    {
        $exists = AppraisalCycle::query()
            ->where('company_id', $companyId)
            ->where('name', $name)
            ->whereDate('period_start', $periodStart)
            ->when($ignoreId !== null, fn (Builder $q) => $q->whereKeyNot($ignoreId))
            ->exists();

        if ($exists) {
            throw ApiErrorException::translated(422, 'performance.cycle_duplicate', 'performance.cycle_duplicate');
        }
    }
}

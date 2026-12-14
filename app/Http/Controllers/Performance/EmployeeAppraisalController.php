<?php

namespace App\Http\Controllers\Performance;

use App\Actions\Performance\CalibrateAppraisalAction;
use App\Actions\Performance\FinalizeAppraisalAction;
use App\Actions\Performance\SubmitAppraisalAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesEmployeeScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Performance\SaveEmployeeAppraisalRequest;
use App\Http\Resources\Performance\EmployeeAppraisalResource;
use App\Models\AppraisalCycle;
use App\Models\AppraisalScore;
use App\Models\EmployeeAppraisal;
use App\Models\KpiIndicator;
use App\Support\Company\CompanyQueryScope;
use App\Support\Performance\AppraisalVisibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Penilaian kinerja karyawan (T6D-PR3, #1393). URL publik memakai `ulid` (Rule 10).
 *
 * Akses (UU PDP & SoD): daftar & detail hanya untuk karyawan terkait, reviewer, atau HR ber-izin
 * (pengguna lain menerima 404 seragam). Karyawan/cabang/siklus di luar perusahaan aktif ditolak
 * sebelum validasi. Transisi (submit/calibrate/finalize) memakai aksi terpisah.
 */
class EmployeeAppraisalController extends Controller
{
    use EnforcesEmployeeScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    /** @var list<string> */
    private const RELATIONS = ['employee:id,name', 'cycle:id,ulid,name,status', 'scores'];

    public function __construct(
        private readonly SubmitAppraisalAction $submit,
        private readonly CalibrateAppraisalAction $calibrate,
        private readonly FinalizeAppraisalAction $finalize,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);

        $appraisals = EmployeeAppraisal::query()
            ->with(self::RELATIONS)
            ->tap(fn (Builder $q) => CompanyQueryScope::apply($q, $this->activeCompanyId($request)))
            ->tap(fn (Builder $q) => AppraisalVisibility::applyTo($q, $request->user()))
            ->when($scopedBranchId !== null, fn (Builder $q) => $q->where('branch_id', $scopedBranchId))
            ->orderByDesc('id')
            ->paginate($perPage);

        return EmployeeAppraisalResource::collection($appraisals)->response();
    }

    public function show(Request $request, EmployeeAppraisal $employeeAppraisal): JsonResponse
    {
        $this->abortUnlessVisible($request, $employeeAppraisal);

        return (new EmployeeAppraisalResource($employeeAppraisal->load(self::RELATIONS)))->response();
    }

    public function store(SaveEmployeeAppraisalRequest $request): JsonResponse
    {
        $this->abortUnlessEmployeeInTenantScope($request, $request->input('employee_id'));
        $cycle = $this->cycleInActiveCompany($request, $request->input('appraisal_cycle_id'));

        $validated = $request->validated();
        $companyId = $this->activeCompanyId($request);
        $this->assertNotClosedCycle($cycle);
        $this->assertNoDuplicate((int) $cycle->id, (int) $validated['employee_id']);

        $appraisal = EmployeeAppraisal::query()->create([
            ...$validated,
            'appraisal_cycle_id' => $cycle->id,
            'company_id' => $companyId,
            'branch_id' => $cycle->branch_id,
            'status' => EmployeeAppraisal::STATUS_DRAFT,
        ]);

        return (new EmployeeAppraisalResource($appraisal->refresh()->load(self::RELATIONS)))->response()->setStatusCode(201);
    }

    public function update(SaveEmployeeAppraisalRequest $request, EmployeeAppraisal $employeeAppraisal): JsonResponse
    {
        $this->abortUnlessVisible($request, $employeeAppraisal);

        $cycle = AppraisalCycle::query()->whereKey($employeeAppraisal->appraisal_cycle_id)->firstOrFail();
        $this->assertMutableAppraisal($employeeAppraisal, $cycle);

        $validated = $request->validated();

        if (array_key_exists('employee_id', $validated)) {
            $this->abortUnlessEmployeeInTenantScope($request, $validated['employee_id']);
        }

        $scores = $validated['scores'] ?? null;
        unset($validated['scores']);

        return DB::transaction(function () use ($request, $employeeAppraisal, $validated, $scores): JsonResponse {
            if ($scores !== null) {
                $this->syncScores($request, $employeeAppraisal, $scores);
            }

            $employeeAppraisal->update($validated);

            return (new EmployeeAppraisalResource($employeeAppraisal->refresh()->load(self::RELATIONS)))->response();
        });
    }

    public function destroy(Request $request, EmployeeAppraisal $employeeAppraisal): JsonResponse
    {
        $this->abortUnlessVisible($request, $employeeAppraisal);

        return DB::transaction(function () use ($employeeAppraisal): JsonResponse {
            /** @var EmployeeAppraisal $locked */
            $locked = EmployeeAppraisal::query()->whereKey($employeeAppraisal->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== EmployeeAppraisal::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'performance.appraisal_not_draft', 'performance.appraisal_not_draft');
            }

            return $this->destroyModel($locked);
        });
    }

    public function submit(Request $request, EmployeeAppraisal $employeeAppraisal): JsonResponse
    {
        $this->abortUnlessVisible($request, $employeeAppraisal);

        $appraisal = $this->submit->handle($employeeAppraisal);

        return (new EmployeeAppraisalResource($appraisal->load(self::RELATIONS)))->response();
    }

    public function calibrate(Request $request, EmployeeAppraisal $employeeAppraisal): JsonResponse
    {
        $this->abortUnlessVisible($request, $employeeAppraisal);

        $appraisal = $this->calibrate->handle(
            $employeeAppraisal,
            (int) $request->user()->id,
            AppraisalVisibility::isHr($request->user()),
        );

        return (new EmployeeAppraisalResource($appraisal->load(self::RELATIONS)))->response();
    }

    public function finalize(Request $request, EmployeeAppraisal $employeeAppraisal): JsonResponse
    {
        $this->abortUnlessVisible($request, $employeeAppraisal);

        $appraisal = $this->finalize->handle($employeeAppraisal);

        return (new EmployeeAppraisalResource($appraisal->load(self::RELATIONS)))->response();
    }

    /**
     * Penilaian tak terlihat oleh pemanggil = 404 seragam (tanpa oracle keberadaan), termasuk
     * penilaian perusahaan lain.
     */
    private function abortUnlessVisible(Request $request, EmployeeAppraisal $appraisal): void
    {
        if (! AppraisalVisibility::canView($appraisal, $request->user())) {
            throw new NotFoundHttpException;
        }

        $this->abortUnlessBranchInScope($appraisal->branch_id);
    }

    /**
     * Siklus harus milik perusahaan aktif; selain itu 404 seragam sebelum validasi.
     */
    private function cycleInActiveCompany(Request $request, mixed $cycleId): AppraisalCycle
    {
        $cycle = is_scalar($cycleId)
            ? AppraisalCycle::query()->whereKey((int) $cycleId)->first()
            : null;

        if ($cycle === null || (int) $cycle->company_id !== $this->activeCompanyId($request)) {
            throw new NotFoundHttpException;
        }

        return $cycle;
    }

    private function assertNotClosedCycle(AppraisalCycle $cycle): void
    {
        if ($cycle->isClosed()) {
            throw ApiErrorException::translated(422, 'performance.cycle_closed', 'performance.cycle_closed');
        }
    }

    private function assertMutableAppraisal(EmployeeAppraisal $appraisal, AppraisalCycle $cycle): void
    {
        $this->assertNotClosedCycle($cycle);

        if ($appraisal->status !== EmployeeAppraisal::STATUS_DRAFT) {
            throw ApiErrorException::translated(422, 'performance.appraisal_not_draft', 'performance.appraisal_not_draft');
        }
    }

    /**
     * @param  list<array{kpi_indicator_id: int|string, score: int|float|string}>  $scores
     */
    private function syncScores(Request $request, EmployeeAppraisal $appraisal, array $scores): void
    {
        $companyId = $this->activeCompanyId($request);
        $indicatorIds = array_map(static fn (array $row): int => (int) $row['kpi_indicator_id'], $scores);

        $owned = KpiIndicator::query()
            ->where('company_id', $companyId)
            ->whereIn('id', $indicatorIds)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        if (count(array_diff($indicatorIds, $owned)) > 0) {
            throw new NotFoundHttpException;
        }

        AppraisalScore::query()
            ->where('employee_appraisal_id', $appraisal->id)
            ->whereNotIn('kpi_indicator_id', $indicatorIds)
            ->delete();

        foreach ($scores as $row) {
            AppraisalScore::query()->updateOrCreate(
                [
                    'employee_appraisal_id' => $appraisal->id,
                    'kpi_indicator_id' => (int) $row['kpi_indicator_id'],
                ],
                [
                    'score' => (string) $row['score'],
                    'weighted_score' => '0.00',
                ],
            );
        }
    }

    private function assertNoDuplicate(int $cycleId, int $employeeId): void
    {
        $exists = EmployeeAppraisal::query()
            ->where('appraisal_cycle_id', $cycleId)
            ->where('employee_id', $employeeId)
            ->exists();

        if ($exists) {
            throw ApiErrorException::translated(422, 'performance.appraisal_duplicate', 'performance.appraisal_duplicate');
        }
    }
}

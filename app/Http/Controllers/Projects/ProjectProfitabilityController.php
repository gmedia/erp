<?php

namespace App\Http\Controllers\Projects;

use App\Actions\Projects\ExportProjectProfitabilityReportAction;
use App\Actions\Projects\IndexProjectProfitabilityReportAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\ScopesProjectChildren;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\ProjectProfitabilityReportRequest;
use App\Models\Project;
use App\Services\Projects\ProjectProfitabilityService;
use App\Support\Access\BranchScopeResolver;
use App\Support\Projects\ProjectRuleSet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Profitabilitas proyek (T4C-PR3a, #1105). Branch-scoped: proyek di luar cabang user -> 404, dicek SEBELUM
 * validasi filter (tanpa oracle lintas cabang). Rute memakai ULID. Hanya baca.
 */
class ProjectProfitabilityController extends Controller
{
    use ResolvesCompanyScope;
    use ScopesProjectChildren;

    public function __construct(
        private readonly ProjectProfitabilityService $service,
        private readonly IndexProjectProfitabilityReportAction $report,
        private readonly ExportProjectProfitabilityReportAction $exportAction,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $branchIds = $this->scopedBranchIds($request);
        $companyId = $this->activeCompanyId($request);
        [$from, $to] = $this->dateRange($request);
        $filters = $request->query();

        $projects = $this->report->query($filters, $branchIds, $companyId)
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        $metrics = $this->service->summarize(collect($projects->items()), $from, $to);

        return response()->json([
            'data' => array_values($metrics),
            'meta' => [
                'current_page' => $projects->currentPage(),
                'last_page' => $projects->lastPage(),
                'per_page' => $projects->perPage(),
                'total' => $projects->total(),
                'from' => $projects->firstItem() ?? 0,
                'to' => $projects->lastItem() ?? 0,
            ],
            // KPI atas seluruh hasil filter (bukan hanya halaman aktif), identik dengan baris ekspor.
            'summary' => ['totals' => $this->report->summarize($filters, $branchIds, $from, $to, $companyId)],
        ]);
    }

    /**
     * Ekspor Excel/CSV: filter dan angka identik dengan daftar. `date_*` divalidasi FormRequest.
     */
    public function export(ProjectProfitabilityReportRequest $request): JsonResponse
    {
        $branchIds = $this->scopedBranchIds($request);
        $companyId = $this->activeCompanyId($request);
        $validated = $request->validated();
        ProjectRuleSet::assertOrdered($validated['date_from'] ?? null, $validated['date_to'] ?? null, 'date_to');

        return $this->exportAction->execute($request, $branchIds, $companyId);
    }

    public function show(Request $request, Project $project): JsonResponse
    {
        // Cakupan perusahaan + cabang SEBELUM validasi query (tanpa oracle lintas perusahaan).
        $this->ensureBranchInCompanyScope($request, $project->branch_id);

        [$from, $to] = $this->dateRange($request);
        $project->loadMissing('customer');

        return response()->json(['data' => $this->service->detail($project, $from, $to)]);
    }

    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * Cabang yang boleh dilihat: cabang terpilih, atau seluruh cabang yang diizinkan user di perusahaan aktif
     * (setara BranchScopeResolver::applyScope()).
     *
     * @return array<int, int>
     */
    private function scopedBranchIds(Request $request): array
    {
        $user = $request->user();
        $companyId = $this->resolveActiveCompanyId($request);
        $resolver = app(BranchScopeResolver::class);
        // input(): query (GET) maupun body JSON (POST ekspor); nilai tidak valid dianggap tidak ada (sudah ditolak FormRequest).
        $branchIdRaw = $request->input('branch_id');
        $scopedBranchId = $resolver->resolve(
            $user,
            (is_int($branchIdRaw) || is_string($branchIdRaw)) && preg_match('/\A[1-9]\d{0,17}\z/', (string) $branchIdRaw) === 1 ? (int) $branchIdRaw : null,
            companyId: $companyId,
        );

        return $scopedBranchId !== null ? [$scopedBranchId] : $resolver->allowedBranchIds($user, $companyId);
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function dateRange(Request $request): array
    {
        $from = $this->dateOrNull($request->query('date_from'));
        $to = $this->dateOrNull($request->query('date_to'));

        if ($from !== null && $to !== null && $from > $to) {
            throw ApiErrorException::translated(422, 'project_profitability.invalid_filter', 'project_profitability.invalid_filter');
        }

        return [$from, $to];
    }

    private function dateOrNull(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) !== 1 || strtotime($value) === false
            || date('Y-m-d', (int) strtotime($value)) !== $value) {
            throw ApiErrorException::translated(422, 'project_profitability.invalid_filter', 'project_profitability.invalid_filter');
        }

        return $value;
    }
}

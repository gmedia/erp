<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reports;

use App\Actions\BusinessHealthCheck\ExportBusinessHealthCheckPdfAction;
use App\Actions\BusinessHealthCheck\GenerateBusinessHealthCheckAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BusinessHealthCheck;
use App\Models\User;
use App\Services\BusinessHealthCheck\BhcBenchmarkRegistry;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Endpoint Business Health Check (BHC-PR6, #1225; blueprint §4.1.1). Route key `ulid` (Rule 10).
 *
 * Isolasi fail-closed: perusahaan aktif dari `CompanyScopeResolver` (record perusahaan lain = 404 seragam) dan cabang
 * dari `BranchScopeResolver::resolve(strict: true)`. Laporan konsolidasi (`branch_id` null) HANYA untuk user
 * `view_all_branches`; user terikat satu cabang tidak pernah dapat membuat, melihat, mendaftar, atau mengunduh PDF-nya.
 */
class BusinessHealthCheckController extends Controller
{
    use ResolvesCompanyScope;

    private const GRADES = [
        BusinessHealthCheck::GRADE_VERY_HEALTHY,
        BusinessHealthCheck::GRADE_HEALTHY,
        BusinessHealthCheck::GRADE_FAIR,
        BusinessHealthCheck::GRADE_WATCH,
        BusinessHealthCheck::GRADE_CRITICAL,
    ];

    public function __construct(private readonly BranchScopeResolver $branchResolver) {}

    public function index(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        $companyId = $this->activeCompanyId($request);
        $canViewAll = $this->branchResolver->userCanViewAllBranches($user);

        $filters = $request->validate([
            'branch_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'consolidated' => ['bail', 'nullable', 'boolean'],
            'health_grade' => ['bail', 'nullable', 'string', Rule::in(self::GRADES)],
            'per_page' => ['bail', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = BusinessHealthCheck::query()->where('company_id', $companyId)->with('branch:id,name');

        if ($request->boolean('consolidated')) {
            if (! $canViewAll) {
                throw $this->branchForbidden();
            }
            $query->whereNull('branch_id');
        } elseif (isset($filters['branch_id'])) {
            $branchId = $this->branchResolver->resolve($user, (int) $filters['branch_id'], strict: true, companyId: $companyId);
            $query->where('branch_id', $branchId);
        } elseif (! $canViewAll) {
            // Tanpa hak view_all_branches: tidak pernah baris konsolidasi, hanya cabang user. Resolusi
            // strict fail-closed: user tanpa penempatan cabang aktif mendapat 403, bukan seluruh cabang.
            $branchId = $this->branchResolver->resolve($user, null, strict: true, companyId: $companyId);
            $query->where('branch_id', $branchId);
        }

        if (isset($filters['health_grade'])) {
            $query->where('health_grade', $filters['health_grade']);
        }

        $paginator = $query->orderByDesc('period_end')->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 15));

        return response()->json([
            ...$paginator->toArray(),
            'data' => $paginator->getCollection()
                ->map(fn (BusinessHealthCheck $check): array => $this->serialize($check, detailed: false))
                ->values()
                ->all(),
        ]);
    }

    public function store(Request $request, GenerateBusinessHealthCheckAction $action): JsonResponse
    {
        $user = $this->currentUser();
        $companyId = $this->activeCompanyId($request);

        // Hanya bentuk payload (tanpa aturan `exists`): kepemilikan cabang diputuskan resolver (403 seragam).
        $validated = $request->validate([
            'title' => ['bail', 'required', 'string', 'max:150'],
            'branch_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'period_start' => ['bail', 'required', 'string', 'date_format:Y-m-d'],
            'period_end' => ['bail', 'required', 'string', 'date_format:Y-m-d', 'after_or_equal:period_start'],
            'comparison_start' => ['bail', 'nullable', 'required_with:comparison_end', 'string', 'date_format:Y-m-d'],
            'comparison_end' => ['bail', 'nullable', 'required_with:comparison_start', 'string', 'date_format:Y-m-d', 'after_or_equal:comparison_start'],
            'industry_benchmark_profile' => ['bail', 'nullable', 'string', Rule::in(BhcBenchmarkRegistry::PROFILES)],
            'enrich_with_ai' => ['bail', 'nullable', 'boolean'],
            'locale' => ['bail', 'nullable', 'string', Rule::in(['id', 'en'])],
        ]);

        $requested = isset($validated['branch_id']) ? (int) $validated['branch_id'] : null;
        $branchId = $this->resolveBranch($user, $requested, $companyId);

        $check = $action->execute($companyId, $branchId, $user, [
            ...$validated,
            'enrich_with_ai' => $request->boolean('enrich_with_ai'),
        ]);

        return response()->json(['data' => $this->serialize($check->load('branch:id,name'))], 201);
    }

    public function show(Request $request, BusinessHealthCheck $businessHealthCheck): JsonResponse
    {
        $this->authorizeRecord($request, $businessHealthCheck);

        return response()->json(['data' => $this->serialize($businessHealthCheck->load('branch:id,name'))]);
    }

    public function exportPdf(Request $request, BusinessHealthCheck $businessHealthCheck, ExportBusinessHealthCheckPdfAction $action): Response
    {
        $this->authorizeRecord($request, $businessHealthCheck);

        $locale = $request->query('locale');
        $pdf = $action->execute($businessHealthCheck, is_string($locale) && in_array($locale, ['id', 'en'], true) ? $locale : null);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="business-health-check-' . $businessHealthCheck->ulid . '.pdf"',
        ]);
    }

    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * Cabang efektif untuk pembuatan. Konsolidasi (null) hanya untuk `view_all_branches`.
     *
     * @throws ApiErrorException 403
     */
    private function resolveBranch(User $user, ?int $requested, int $companyId): ?int
    {
        $canViewAll = $this->branchResolver->userCanViewAllBranches($user);

        if ($requested === null && ! $canViewAll) {
            throw $this->branchForbidden();
        }

        $branchId = $this->branchResolver->resolve($user, $requested, strict: true, companyId: $companyId);

        // Pertahanan berlapis: hasil null (konsolidasi) tidak pernah boleh sampai ke user terikat cabang.
        if ($branchId === null && ! $canViewAll) {
            throw $this->branchForbidden();
        }

        return $branchId;
    }

    /**
     * Perusahaan lain = 404 seragam (anti-oracle); konsolidasi tanpa hak atau cabang di luar izin = 403.
     */
    private function authorizeRecord(Request $request, BusinessHealthCheck $check): void
    {
        $user = $this->currentUser();
        $companyId = $this->activeCompanyId($request);

        abort_if((int) $check->company_id !== $companyId, 404);

        if ($check->branch_id === null) {
            if (! $this->branchResolver->userCanViewAllBranches($user)) {
                throw $this->branchForbidden();
            }

            return;
        }

        // Strict: user tanpa penempatan cabang aktif atau cabang di luar izin = 403 (fail-closed).
        $this->branchResolver->resolve($user, (int) $check->branch_id, strict: true, companyId: $companyId);
    }

    private function currentUser(): User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : throw ApiErrorException::translated(403, 'assistant.no_employee', 'assistant.no_employee');
    }

    private function branchForbidden(): ApiErrorException
    {
        return ApiErrorException::translated(403, 'assistant.branch_forbidden', 'assistant.branch_forbidden');
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(BusinessHealthCheck $check, bool $detailed = true): array
    {
        $branch = $check->branch;
        $data = [
            'id' => $check->id,
            'ulid' => $check->ulid,
            'company_id' => $check->company_id,
            'branch_id' => $check->branch_id,
            'branch' => $branch instanceof Branch ? ['id' => $branch->id, 'name' => $branch->name] : null,
            'fiscal_year_id' => $check->fiscal_year_id,
            'title' => $check->title,
            'period_start' => $check->period_start->toDateString(),
            'period_end' => $check->period_end->toDateString(),
            'comparison_start' => $check->comparison_start?->toDateString(),
            'comparison_end' => $check->comparison_end?->toDateString(),
            'overall_score' => (string) $check->overall_score,
            'previous_overall_score' => $check->previous_overall_score === null ? null : (string) $check->previous_overall_score,
            'health_grade' => $check->health_grade,
            'data_completeness_pct' => (string) $check->data_completeness_pct,
            'narrative_source' => $check->narrative_source,
            'llm_model_used' => $check->llm_model_used,
            'industry_benchmark_profile' => $check->industry_benchmark_profile,
            'generated_by' => $check->generated_by,
            'generated_at' => $check->generated_at->toIso8601String(),
        ];

        if (! $detailed) {
            return $data;
        }

        return $data + [
            'executive_summary' => $check->executive_summary,
            'dimensions_payload' => $check->dimensions_payload,
            'priority_recommendations' => $check->priority_recommendations,
        ];
    }
}

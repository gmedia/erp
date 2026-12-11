<?php

namespace App\Http\Controllers\Manufacturing;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Manufacturing\QcInspectionPlanRequest;
use App\Http\Resources\Manufacturing\QcInspectionPlanResource;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\QcInspection;
use App\Models\QcInspectionPlan;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * CRUD rencana inspeksi mutu (T6B-PR3, #1334).
 *
 * Record lintas perusahaan/cabang -> 404 (anti-IDOR). FK payload (`branch_id`,
 * `product_id`, `product_category_id`) divalidasi dengan 422 seragam
 * `qc.scope_mismatch`, sehingga id yang tidak ada dan id milik tenant lain
 * menghasilkan respons identik (tanpa existence oracle).
 */
class QcInspectionPlanController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(QcInspectionPlanRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $companyId = $this->activeCompanyId($request);
        $allowedBranchId = $this->resolveBranchScope(null);

        $query = QcInspectionPlan::query()
            ->tap(fn (Builder $builder) => CompanyQueryScope::apply($builder, $companyId))
            ->with($this->relations());

        if ($allowedBranchId !== null) {
            $query->where(fn (Builder $branch) => $branch
                ->whereNull('branch_id')
                ->orWhere('branch_id', $allowedBranchId));
        }

        $query->when($validated['stage'] ?? null, fn (Builder $builder, mixed $stage) => $builder->where('stage', $stage));
        $query->when($validated['product_id'] ?? null, fn (Builder $builder, mixed $id) => $builder->where('product_id', (int) $id));
        $query->when(
            $validated['product_category_id'] ?? null,
            fn (Builder $builder, mixed $id) => $builder->where('product_category_id', (int) $id),
        );

        if (array_key_exists('is_active', $validated) && $validated['is_active'] !== null) {
            $query->where('is_active', (bool) $validated['is_active']);
        }

        $query->when($validated['search'] ?? null, function (Builder $builder, mixed $search): void {
            $term = '%' . addcslashes((string) $search, '%_\\') . '%';
            $builder->where(fn (Builder $inner) => $inner
                ->where('code', 'like', $term)
                ->orWhere('name', 'like', $term));
        });

        $plans = $query
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->paginate((int) ($validated['per_page'] ?? 50));

        return QcInspectionPlanResource::collection($plans)->response();
    }

    public function store(QcInspectionPlanRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->resolveBranchForStore($validated, $companyId);

        $this->assertProductScope($companyId, $this->intOrNull($validated['product_id'] ?? null));
        $this->assertCategoryScope($this->intOrNull($validated['product_category_id'] ?? null));
        $this->assertCodeUnique($companyId, (string) $validated['code']);

        try {
            $plan = QcInspectionPlan::query()->create([
                ...$validated,
                'company_id' => $companyId,
                'branch_id' => $branchId,
            ]);
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw ApiErrorException::translated(422, 'qc.plan_code_duplicate', 'qc_api.plan_code_duplicate');
            }

            throw $exception;
        }

        $plan->load($this->relations());

        return (new QcInspectionPlanResource($plan))->response()->setStatusCode(201);
    }

    public function show(Request $request, QcInspectionPlan $qcInspectionPlan): JsonResponse
    {
        $this->ensureAccessible($request, $qcInspectionPlan);
        $qcInspectionPlan->load($this->relations());

        return (new QcInspectionPlanResource($qcInspectionPlan))->response();
    }

    public function update(QcInspectionPlanRequest $request, QcInspectionPlan $qcInspectionPlan): JsonResponse
    {
        $this->ensureAccessible($request, $qcInspectionPlan);

        $validated = $request->validated();
        $companyId = (int) $qcInspectionPlan->company_id;
        $allowedBranchId = $this->resolveBranchScope(null);

        if (array_key_exists('branch_id', $validated) && $allowedBranchId === null) {
            $branchId = $this->intOrNull($validated['branch_id']);
            $this->assertBranchScope($companyId, $branchId);
        } else {
            unset($validated['branch_id']);
        }

        $productId = array_key_exists('product_id', $validated)
            ? $this->intOrNull($validated['product_id'])
            : $this->intOrNull($qcInspectionPlan->getAttribute('product_id'));

        $categoryId = array_key_exists('product_category_id', $validated)
            ? $this->intOrNull($validated['product_category_id'])
            : $this->intOrNull($qcInspectionPlan->getAttribute('product_category_id'));

        $this->assertProductScope($companyId, $productId);
        $this->assertCategoryScope($categoryId);

        if (array_key_exists('code', $validated) && (string) $validated['code'] !== $qcInspectionPlan->code) {
            $this->assertCodeUnique($companyId, (string) $validated['code']);
        }

        $qcInspectionPlan->update($validated);
        $qcInspectionPlan->load($this->relations());

        return (new QcInspectionPlanResource($qcInspectionPlan))->response();
    }

    public function destroy(Request $request, QcInspectionPlan $qcInspectionPlan): JsonResponse
    {
        $this->ensureAccessible($request, $qcInspectionPlan);

        if (QcInspection::query()->where('qc_inspection_plan_id', $qcInspectionPlan->id)->exists()) {
            throw ApiErrorException::translated(422, 'qc.plan_in_use', 'qc_api.plan_in_use');
        }

        return $this->destroyModel($qcInspectionPlan);
    }

    /**
     * Aturan lintas perusahaan disamarkan sebagai 404 (bukan 403) sebelum validasi FormRequest.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * Scope payload FK ditegakkan controller dengan 422 seragam di `assert*Scope()`,
     * bukan 403 generik trait (anti existence-oracle).
     *
     * @param  array<string, mixed>  $validated
     */
    private function ensurePayloadInCompanyScope(Request $request, array $validated): void
    {
        // Intentionally empty. Scope payload ditangani controller dengan 422 terlokalisasi.
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function resolveBranchForStore(array $validated, int $companyId): ?int
    {
        $branchId = $this->intOrNull($validated['branch_id'] ?? null);
        $this->assertBranchScope($companyId, $branchId);

        return $this->resolveBranchScope(null) ?? $branchId;
    }

    private function assertBranchScope(int $companyId, ?int $branchId): void
    {
        if ($branchId === null) {
            return;
        }

        $branch = Branch::query()->whereKey($branchId)->first(['id', 'company_id']);

        if ($branch === null) {
            throw $this->scopeMismatch();
        }

        $branchCompanyId = $branch->company_id !== null
            ? (int) $branch->company_id
            : app(CompanyScopeResolver::class)->defaultCompanyId();

        if ($branchCompanyId !== $companyId) {
            throw $this->scopeMismatch();
        }

        $allowedBranchId = $this->resolveBranchScope(null);

        if ($allowedBranchId !== null && $branchId !== $allowedBranchId) {
            throw $this->scopeMismatch();
        }
    }

    private function assertProductScope(int $companyId, ?int $productId): void
    {
        if ($productId === null) {
            return;
        }

        // Produk tidak ada dan produk perusahaan lain -> 422 identik.
        $exists = Product::query()
            ->visibleToCompany($companyId)
            ->whereKey($productId)
            ->exists();

        if (! $exists) {
            throw $this->scopeMismatch();
        }
    }

    private function assertCategoryScope(?int $categoryId): void
    {
        if ($categoryId === null) {
            return;
        }

        if (! ProductCategory::query()->whereKey($categoryId)->exists()) {
            throw $this->scopeMismatch();
        }
    }

    private function assertCodeUnique(int $companyId, string $code): void
    {
        if (QcInspectionPlan::query()->where('company_id', $companyId)->where('code', $code)->exists()) {
            throw ApiErrorException::translated(422, 'qc.plan_code_duplicate', 'qc_api.plan_code_duplicate');
        }
    }

    private function ensureAccessible(Request $request, QcInspectionPlan $plan): void
    {
        if ((int) $plan->company_id !== $this->activeCompanyId($request)) {
            throw new NotFoundHttpException;
        }

        $allowedBranchId = $this->resolveBranchScope(null);
        $branchId = $plan->getAttribute('branch_id');

        if ($allowedBranchId !== null && $branchId !== null && (int) $branchId !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    private function scopeMismatch(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'qc.scope_mismatch', 'qc_api.scope_mismatch');
    }

    private function intOrNull(mixed $value): ?int
    {
        if (! is_scalar($value)) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT);

        return $id === false || $id < 1 ? null : (int) $id;
    }

    /**
     * @return list<string>
     */
    private function relations(): array
    {
        return ['branch', 'product', 'productCategory'];
    }
}

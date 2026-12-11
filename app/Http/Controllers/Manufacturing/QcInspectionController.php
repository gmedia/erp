<?php

namespace App\Http\Controllers\Manufacturing;

use App\Actions\Manufacturing\SyncQcInspectionLotStatusAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Manufacturing\QcInspectionRequest;
use App\Http\Requests\Manufacturing\RecordQcInspectionRequest;
use App\Http\Resources\Manufacturing\QcInspectionResource;
use App\Models\Branch;
use App\Models\GoodsReceipt;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductLot;
use App\Models\QcInspection;
use App\Models\QcInspectionPlan;
use App\Models\QcLotDisposition;
use App\Models\Warehouse;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * CRUD catatan inspeksi mutu + perekaman hasil (T6B-PR3, #1334).
 *
 * Semua FK payload divalidasi dengan 422 seragam (`qc.scope_mismatch`, `qc.source_mismatch`).
 * Record lintas perusahaan/cabang -> 404 (anti-IDOR). Status berubah hanya lewat endpoint
 * `record` dengan matriks transisi eksplisit; status terminal tidak dapat diubah lagi.
 */
class QcInspectionController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(QcInspectionRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $companyId = $this->activeCompanyId($request);
        $allowedBranchId = $this->resolveBranchScope(null);

        $query = QcInspection::query()
            ->tap(fn (Builder $builder) => CompanyQueryScope::apply($builder, $companyId))
            ->with($this->relations());

        if ($allowedBranchId !== null) {
            $query->where(fn (Builder $branch) => $branch
                ->whereNull('branch_id')
                ->orWhere('branch_id', $allowedBranchId));
        }

        foreach (['qc_inspection_plan_id', 'product_id', 'product_lot_id'] as $column) {
            $query->when(
                $validated[$column] ?? null,
                fn (Builder $builder, mixed $id) => $builder->where($column, (int) $id),
            );
        }

        $query->when($validated['source_type'] ?? null, fn (Builder $builder, mixed $type) => $builder->where('source_type', $type));
        $query->when($validated['status'] ?? null, fn (Builder $builder, mixed $status) => $builder->where('status', $status));

        $query->when($validated['search'] ?? null, function (Builder $builder, mixed $search): void {
            $term = '%' . addcslashes((string) $search, '%_\\') . '%';
            $builder->where('inspection_number', 'like', $term);
        });

        $inspections = $query
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->paginate((int) ($validated['per_page'] ?? 50));

        return QcInspectionResource::collection($inspections)->response();
    }

    public function store(QcInspectionRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $companyId = $this->activeCompanyId($request);
        $attributes = $this->prepareAttributes($validated, null, $companyId);

        $this->assertInspectionNumberUnique($companyId, (string) $attributes['inspection_number']);

        try {
            $inspection = QcInspection::query()->create([
                ...$attributes,
                'company_id' => $companyId,
                'status' => QcInspection::STATUS_DRAFT,
                'inspected_qty' => $attributes['inspected_qty'] ?? '0.0000',
                'passed_qty' => $attributes['passed_qty'] ?? '0.0000',
                'failed_qty' => $attributes['failed_qty'] ?? '0.0000',
            ]);
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw ApiErrorException::translated(422, 'qc.inspection_number_duplicate', 'qc_api.inspection_number_duplicate');
            }

            throw $exception;
        }

        $inspection->load($this->relations());

        return (new QcInspectionResource($inspection))->response()->setStatusCode(201);
    }

    public function show(Request $request, QcInspection $qcInspection): JsonResponse
    {
        $this->ensureAccessible($request, $qcInspection);
        $qcInspection->load($this->relations());

        return (new QcInspectionResource($qcInspection))->response();
    }

    public function update(QcInspectionRequest $request, QcInspection $qcInspection): JsonResponse
    {
        $this->ensureAccessible($request, $qcInspection);

        $validated = $request->validated();
        $attributes = $this->prepareAttributes($validated, $qcInspection, (int) $qcInspection->company_id);

        if (array_key_exists('inspection_number', $attributes)
            && (string) $attributes['inspection_number'] !== $qcInspection->inspection_number) {
            $this->assertInspectionNumberUnique((int) $qcInspection->company_id, (string) $attributes['inspection_number']);
        }

        $qcInspection->update($attributes);
        $qcInspection->load($this->relations());

        return (new QcInspectionResource($qcInspection))->response();
    }

    /**
     * Rekam hasil checklist: transisi status + kuantitas + hasil JSON.
     */
    public function record(RecordQcInspectionRequest $request, QcInspection $qcInspection): JsonResponse
    {
        $this->ensureAccessible($request, $qcInspection);

        $validated = $request->validated();
        $target = (string) $validated['status'];

        if (! in_array($qcInspection->status, [QcInspection::STATUS_DRAFT, QcInspection::STATUS_IN_PROGRESS], true)
            || ! in_array($target, QcInspection::TRANSITIONS[$qcInspection->status], true)) {
            throw ApiErrorException::translated(422, 'qc.invalid_status_transition', 'qc_api.invalid_status_transition');
        }

        $userId = Auth::id();

        DB::transaction(function () use ($qcInspection, $validated, $target, $userId): void {
            foreach (['inspected_qty', 'passed_qty', 'failed_qty'] as $column) {
                $value = $validated[$column] ?? null;

                if ($value !== null && $value !== '') {
                    $qcInspection->setAttribute($column, bcadd((string) $value, '0', 4));
                }
            }

            if (array_key_exists('results', $validated)) {
                $qcInspection->results = $validated['results'];
            }

            if (array_key_exists('notes', $validated)) {
                $qcInspection->notes = $validated['notes'];
            }

            $qcInspection->status = $target;
            $qcInspection->inspector_user_id = $userId;
            $qcInspection->inspected_at = now();
            $qcInspection->save();

            // PR4: karantina/rilis lot tertaut di transaksi yang sama dengan hasil inspeksi.
            app(SyncQcInspectionLotStatusAction::class)->execute($qcInspection, $userId);
        });

        $qcInspection->load($this->relations());

        return (new QcInspectionResource($qcInspection))->response();
    }

    public function destroy(Request $request, QcInspection $qcInspection): JsonResponse
    {
        $this->ensureAccessible($request, $qcInspection);

        // FK qc_lot_dispositions.qc_inspection_id RESTRICT: 422 in-use, bukan 500.
        if (QcLotDisposition::query()->where('qc_inspection_id', $qcInspection->id)->exists()) {
            throw ApiErrorException::translated(422, 'qc.inspection_in_use', 'qc_api.inspection_in_use');
        }

        return $this->destroyModel($qcInspection);
    }

    /**
     * Aturan lintas perusahaan disamarkan sebagai 404 (bukan 403) sebelum validasi FormRequest.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * Scope payload FK ditegakkan controller dengan 422 seragam, bukan 403 generik trait.
     *
     * @param  array<string, mixed>  $validated
     */
    private function ensurePayloadInCompanyScope(Request $request, array $validated): void
    {
        // Intentionally empty. Scope payload ditangani controller dengan 422 terlokalisasi.
    }

    /**
     * Normalisasi & validasi seluruh FK payload dengan 422 seragam.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function prepareAttributes(array $validated, ?QcInspection $current, int $companyId): array
    {
        $attributes = $validated;

        $productId = array_key_exists('product_id', $validated)
            ? $this->intOrNull($validated['product_id'])
            : $this->intOrNull($current?->getAttribute('product_id'));

        if ($productId === null) {
            throw $this->scopeMismatch();
        }

        $this->assertProductScope($companyId, $productId);
        $attributes['product_id'] = $productId;

        $planId = array_key_exists('qc_inspection_plan_id', $validated)
            ? $this->intOrNull($validated['qc_inspection_plan_id'])
            : $this->intOrNull($current?->getAttribute('qc_inspection_plan_id'));

        $planBranchId = $this->assertPlanScope($companyId, $planId, $productId);
        $attributes['qc_inspection_plan_id'] = $planId;

        $lotId = array_key_exists('product_lot_id', $validated)
            ? $this->intOrNull($validated['product_lot_id'])
            : $this->intOrNull($current?->getAttribute('product_lot_id'));

        $lotBranchId = $this->assertLotScope($companyId, $lotId, $productId);
        $attributes['product_lot_id'] = $lotId;

        $sourceType = array_key_exists('source_type', $validated)
            ? (string) $validated['source_type']
            : (string) $current?->getAttribute('source_type');

        $sourceId = array_key_exists('source_id', $validated)
            ? $this->intOrNull($validated['source_id'])
            : $this->intOrNull($current?->getAttribute('source_id'));

        if ($sourceId === null) {
            throw $this->sourceMismatch();
        }

        $source = $this->sourceOwnership($sourceType, $sourceId);
        $attributes['source_type'] = $sourceType;
        $attributes['source_id'] = $sourceId;

        $requestedBranchId = array_key_exists('branch_id', $validated)
            ? $this->intOrNull($validated['branch_id'])
            : $this->intOrNull($current?->getAttribute('branch_id'));

        $branchId = $this->resolvePayloadBranch($companyId, $requestedBranchId);
        $branchId ??= $planBranchId;
        $branchId ??= $source['branch_id'];
        $branchId ??= $lotBranchId;

        $this->assertBranchScope($companyId, $branchId);

        if ($source['company_id'] !== null && $source['company_id'] !== $companyId) {
            throw $this->sourceMismatch();
        }

        if ($branchId !== null && $source['branch_id'] !== null && $source['branch_id'] !== $branchId) {
            throw $this->sourceMismatch();
        }

        if ($branchId !== null && $lotBranchId !== null && $lotBranchId !== $branchId) {
            throw $this->scopeMismatch();
        }

        $attributes['branch_id'] = $branchId;
        unset($attributes['company_id']);

        return $attributes;
    }

    /**
     * Cabang payload: cabang user selalu menang; selain itu pakai cabang yang dikirim.
     */
    private function resolvePayloadBranch(int $companyId, ?int $branchId): ?int
    {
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

    /**
     * @return int|null cabang rencana (null bila rencana lintas cabang / tidak dipakai)
     */
    private function assertPlanScope(int $companyId, ?int $planId, int $productId): ?int
    {
        if ($planId === null) {
            return null;
        }

        $plan = QcInspectionPlan::query()
            ->tap(fn (Builder $builder) => CompanyQueryScope::apply($builder, $companyId))
            ->whereKey($planId)
            ->first(['id', 'branch_id', 'product_id', 'is_active']);

        if ($plan === null || ! $plan->is_active) {
            throw $this->scopeMismatch();
        }

        $planProductId = $plan->getAttribute('product_id');

        if ($planProductId !== null && (int) $planProductId !== $productId) {
            throw $this->scopeMismatch();
        }

        $branchId = $plan->getAttribute('branch_id');

        return $branchId === null ? null : (int) $branchId;
    }

    private function assertProductScope(int $companyId, int $productId): void
    {
        $exists = Product::query()
            ->visibleToCompany($companyId)
            ->whereKey($productId)
            ->exists();

        if (! $exists) {
            throw $this->scopeMismatch();
        }
    }

    /**
     * @return int|null cabang lot (null bila lot tidak dipakai)
     */
    private function assertLotScope(int $companyId, ?int $lotId, int $productId): ?int
    {
        if ($lotId === null) {
            return null;
        }

        $lot = ProductLot::query()
            ->tap(fn (Builder $builder) => CompanyQueryScope::apply($builder, $companyId))
            ->whereKey($lotId)
            ->first(['id', 'product_id', 'branch_id']);

        if ($lot === null || (int) $lot->product_id !== $productId) {
            throw $this->scopeMismatch();
        }

        $branchId = $lot->getAttribute('branch_id');

        return $branchId === null ? null : (int) $branchId;
    }

    /**
     * @return array{company_id: int|null, branch_id: int|null}
     */
    private function sourceOwnership(string $sourceType, int $sourceId): array
    {
        if ($sourceType === QcInspection::SOURCE_GOODS_RECEIPT) {
            $receipt = GoodsReceipt::query()->whereKey($sourceId)->first(['id', 'company_id', 'warehouse_id']);

            if ($receipt === null) {
                throw $this->sourceMismatch();
            }

            $warehouse = Warehouse::query()->whereKey($receipt->warehouse_id)->first(['id', 'branch_id']);
            $branchId = $warehouse?->getAttribute('branch_id');
            $branchId = $branchId === null ? null : (int) $branchId;
            $companyId = $receipt->getAttribute('company_id');
            $companyId = $companyId !== null ? (int) $companyId : $this->branchCompanyId($branchId);

            return ['company_id' => $companyId, 'branch_id' => $branchId];
        }

        if ($sourceType === QcInspection::SOURCE_PRODUCTION_ORDER) {
            $order = ProductionOrder::query()->whereKey($sourceId)->first(['id', 'company_id', 'branch_id']);

            if ($order === null) {
                throw $this->sourceMismatch();
            }

            $companyId = $order->getAttribute('company_id');
            $branchId = $order->getAttribute('branch_id');

            return [
                'company_id' => $companyId === null ? null : (int) $companyId,
                'branch_id' => $branchId === null ? null : (int) $branchId,
            ];
        }

        throw $this->sourceMismatch();
    }

    private function branchCompanyId(?int $branchId): ?int
    {
        if ($branchId === null) {
            return null;
        }

        $companyId = Branch::query()->whereKey($branchId)->value('company_id');

        return $companyId === null ? app(CompanyScopeResolver::class)->defaultCompanyId() : (int) $companyId;
    }

    private function assertInspectionNumberUnique(int $companyId, string $number): void
    {
        if (QcInspection::query()->where('company_id', $companyId)->where('inspection_number', $number)->exists()) {
            throw ApiErrorException::translated(422, 'qc.inspection_number_duplicate', 'qc_api.inspection_number_duplicate');
        }
    }

    private function ensureAccessible(Request $request, QcInspection $inspection): void
    {
        if ((int) $inspection->company_id !== $this->activeCompanyId($request)) {
            throw new NotFoundHttpException;
        }

        $allowedBranchId = $this->resolveBranchScope(null);
        $branchId = $inspection->getAttribute('branch_id');

        if ($allowedBranchId !== null && $branchId !== null && (int) $branchId !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    private function scopeMismatch(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'qc.scope_mismatch', 'qc_api.scope_mismatch');
    }

    private function sourceMismatch(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'qc.source_mismatch', 'qc_api.source_mismatch');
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
        return ['branch', 'plan', 'product', 'productLot', 'inspector'];
    }
}

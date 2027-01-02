<?php

namespace App\Http\Controllers;

use App\Actions\Reports\CreateDraftReplenishmentFromForecastAction;
use App\Actions\Reports\ExportDemandForecastReportAction;
use App\Actions\Reports\IndexDemandForecastReportAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\AssertsBranchReferenceScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Reports\CreateDemandForecastReplenishmentRequest;
use App\Http\Requests\Reports\ExportDemandForecastReportRequest;
use App\Http\Requests\Reports\IndexDemandForecastReportRequest;
use App\Http\Resources\Reports\DemandForecastReplenishmentRunResource;
use App\Http\Resources\Reports\DemandForecastReportCollection;
use App\Models\DemandForecastReplenishmentRun;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\Inventory\DemandForecastService;
use App\Support\Company\CompanyQueryScope;
use App\Support\Validation\StrictPositiveInt;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DemandForecastReportController extends Controller
{
    use AssertsBranchReferenceScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope {
        getMiddleware as protected companyScopeMiddleware;
    }

    public function index(
        IndexDemandForecastReportRequest $request,
        IndexDemandForecastReportAction $action,
    ): DemandForecastReportCollection {
        $companyId = $this->activeCompanyId($request);
        $this->ensureWarehouseInScope($request);
        $this->ensureReferencesInScope($request, $companyId);

        $report = $action->report($request, $companyId);
        $paginator = $action->paginate($request, $report['rows']);

        return new DemandForecastReportCollection($paginator, $report['summary']);
    }

    public function export(
        ExportDemandForecastReportRequest $request,
        ExportDemandForecastReportAction $action,
    ): JsonResponse {
        $companyId = $this->activeCompanyId($request);
        $this->ensureWarehouseInScope($request);
        $this->ensureReferencesInScope($request, $companyId);

        return $action->execute($request, ['company_id' => $companyId]);
    }

    public function createReplenishment(
        CreateDemandForecastReplenishmentRequest $request,
        CreateDraftReplenishmentFromForecastAction $action,
    ): JsonResponse {
        $result = $action->execute(
            payload: $request->validated(),
            companyId: $this->activeCompanyId($request),
            actor: $request->user(),
        );

        $status = $result['idempotent_replay'] ? 200 : 201;

        return (new DemandForecastReplenishmentRunResource($result['run'], $result['idempotent_replay']))
            ->response()
            ->setStatusCode($status);
    }

    public function replenishmentHistory(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->resolveBranchFromRequest($request);
        $perPage = max(1, min(100, (int) $request->integer('per_page', 15)));

        $query = DemandForecastReplenishmentRun::query()
            ->with([
                'branch:id,ulid,name',
                'purchaseRequest:id,ulid,pr_number,status',
                'purchaseRfq:id,ulid,number,status',
            ])
            ->orderByDesc('executed_at')
            ->orderByDesc('id');

        CompanyQueryScope::apply($query, $companyId);

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        $targetType = $request->input('target_type');

        if (is_string($targetType) && in_array($targetType, DemandForecastReplenishmentRun::TARGETS, true)) {
            $query->where('target_type', $targetType);
        }

        return DemandForecastReplenishmentRunResource::collection($query->paginate($perPage))
            ->response();
    }

    /**
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return [
            ...$this->companyScopeMiddleware(),
            [
                'middleware' => function (Request $request, Closure $next): Response {
                    if (! $request->isMethodSafe()) {
                        $this->ensureReplenishmentPayloadInBranchScope($request);
                        $this->ensureReplenishmentTargetPermission($request);
                    }

                    return $next($request);
                },
                'options' => [],
            ],
        ];
    }

    /**
     * @return array<string, class-string<Model>>
     */
    protected function payloadReferences(): array
    {
        return [
            'items.*.product_id' => Product::class,
            'supplier_ids' => Supplier::class,
            'suppliers.*.supplier_id' => Supplier::class,
        ];
    }

    private function ensureWarehouseInScope(Request $request): void
    {
        $warehouseId = $request->input('warehouse_id');

        $this->abortUnlessWarehouseInCompanyScope($request, $warehouseId);

        if ($warehouseId === null || $warehouseId === '' || ! is_numeric($warehouseId)) {
            return;
        }

        $scopedBranchId = $this->resolveBranchFromRequest($request);

        if ($scopedBranchId === null) {
            return;
        }

        $warehouse = Warehouse::query()->find((int) $warehouseId, ['id', 'branch_id']);

        if ($warehouse === null) {
            return;
        }

        $warehouseBranchId = $warehouse->branch_id !== null ? (int) $warehouse->branch_id : null;

        if ($warehouseBranchId === null || $warehouseBranchId !== $scopedBranchId) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }
    }

    private function ensureReferencesInScope(Request $request, int $companyId): void
    {
        app(DemandForecastService::class)->assertReferencesVisibleToCompany(
            $request->only(['product_id', 'product_category_id', 'category_id']),
            $companyId,
        );
    }

    private function ensureReplenishmentPayloadInBranchScope(Request $request): void
    {
        $branchId = $this->resolveBranchScope(null);

        if ($branchId === null) {
            return;
        }

        $payload = $request->all();
        $requestedBranchId = StrictPositiveInt::coerce($payload['branch_id'] ?? null);

        if ($requestedBranchId !== null && $requestedBranchId !== $branchId) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        $this->assertReferenceInBranchScope($payload['warehouse_id'] ?? null, Warehouse::class, $branchId);
        $this->assertReferenceInBranchScope($payload['product_id'] ?? null, Product::class, $branchId);

        foreach ((array) ($payload['items'] ?? []) as $item) {
            if (is_array($item)) {
                $this->assertReferenceInBranchScope($item['product_id'] ?? null, Product::class, $branchId);
            }
        }

        foreach ((array) ($payload['supplier_ids'] ?? []) as $supplierId) {
            $this->assertReferenceInBranchScope($supplierId, Supplier::class, $branchId);
        }
    }

    private function ensureReplenishmentTargetPermission(Request $request): void
    {
        $target = $request->input('target_type');
        $permission = match ($target) {
            DemandForecastReplenishmentRun::TARGET_PURCHASE_REQUEST => 'purchase_request.create',
            DemandForecastReplenishmentRun::TARGET_PURCHASE_RFQ => 'purchase_rfq.create',
            default => null,
        };

        if ($permission === null) {
            return;
        }

        $employee = $request->user()?->employee;

        if (! $employee || ! $employee->hasPermission($permission)) {
            throw ApiErrorException::translated(
                403,
                'permission.denied',
                'You do not have permission to perform this action.',
            );
        }
    }
}

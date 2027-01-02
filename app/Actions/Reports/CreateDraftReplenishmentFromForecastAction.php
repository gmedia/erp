<?php

namespace App\Actions\Reports;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Actions\PurchaseRequests\SyncPurchaseRequestItemsAction;
use App\Actions\PurchaseRfqs\CreatePurchaseRfqAction;
use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Concerns\AssignsCompanyId;
use App\Models\DemandForecastReplenishmentRun;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Product;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRfq;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Budget\BudgetCommitmentChecker;
use App\Support\Access\BranchScopeResolver;
use App\Support\Accounting\BcMath;
use App\Support\Company\CompanyQueryScope;
use App\Support\Database\TransactionRetrier;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Opt-in demand forecast replenishment (#2355): creates strictly draft PurchaseRequest or
 * PurchaseRfq documents from selected forecast suggestions, guarded by company/branch
 * isolation and a company-scoped idempotency key stored on the run record.
 */
class CreateDraftReplenishmentFromForecastAction
{
    public function __construct(
        private readonly BranchScopeResolver $branchScope,
        private readonly GenerateDefaultDocumentNumberAction $numbers,
        private readonly SyncPurchaseRequestItemsAction $syncRequestItems,
        private readonly CreatePurchaseRfqAction $createRfq,
        private readonly BudgetCommitmentChecker $budgetChecker,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *     run: DemandForecastReplenishmentRun,
     *     document: PurchaseRequest|PurchaseRfq|null,
     *     idempotent_replay: bool
     * }
     */
    public function execute(array $payload, int $companyId, ?User $actor = null): array
    {
        $targetType = $this->resolveTargetType($payload['target_type'] ?? null);
        $branchId = $this->requiredPositiveInt($payload['branch_id'] ?? null, 'branch_id', 'demand_forecast.invalid_branch');
        $idempotencyKey = $this->resolveIdempotencyKey($payload['idempotency_key'] ?? null);

        $branch = $this->resolveBranch($branchId, $companyId);
        $this->assertActorBranchScope($actor, $companyId, $branchId);

        $existing = DemandForecastReplenishmentRun::query()
            ->where('company_id', $companyId)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            return $this->replay($existing, $companyId, $branchId, $targetType);
        }

        $rawItems = $this->normalizeRawItems($payload['items'] ?? null, $targetType);

        try {
            return TransactionRetrier::run(function () use (
                $payload,
                $rawItems,
                $targetType,
                $branchId,
                $branch,
                $idempotencyKey,
                $companyId,
                $actor,
            ): array {
                $lockedExisting = DemandForecastReplenishmentRun::query()
                    ->where('company_id', $companyId)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($lockedExisting !== null) {
                    return $this->replay($lockedExisting, $companyId, $branchId, $targetType);
                }

                $resolved = $this->resolveReferences($payload, $rawItems, $targetType, $companyId, $branchId);
                $today = Carbon::today();

                $document = $targetType === DemandForecastReplenishmentRun::TARGET_PURCHASE_REQUEST
                    ? $this->createPurchaseRequest($resolved, $companyId, $branchId, $actor, $today)
                    : $this->createPurchaseRfq($resolved, $companyId, $branchId, $branch, $actor, $today);

                $run = DemandForecastReplenishmentRun::query()->create([
                    'company_id' => $companyId,
                    'branch_id' => $branchId,
                    'target_type' => $targetType,
                    'purchase_request_id' => $document instanceof PurchaseRequest ? $document->id : null,
                    'purchase_rfq_id' => $document instanceof PurchaseRfq ? $document->id : null,
                    'idempotency_key' => $idempotencyKey,
                    'item_count' => count($resolved['items']),
                    'total_requested_qty' => $resolved['total_qty'],
                    'forecast_params_json' => $this->forecastParams($payload, $resolved, $branchId),
                    'created_by' => $actor?->id,
                    'executed_at' => now(),
                ]);

                $run->load(['branch', 'purchaseRequest', 'purchaseRfq']);

                return [
                    'run' => $run,
                    'document' => $document,
                    'idempotent_replay' => false,
                ];
            }, 'concurrency.conflict');
        } catch (UniqueConstraintViolationException $exception) {
            $existing = DemandForecastReplenishmentRun::query()
                ->where('company_id', $companyId)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null) {
                return $this->replay($existing, $companyId, $branchId, $targetType);
            }

            throw $exception;
        }
    }

    /**
     * @return array{
     *     run: DemandForecastReplenishmentRun,
     *     document: PurchaseRequest|PurchaseRfq|null,
     *     idempotent_replay: bool
     * }
     */
    private function replay(
        DemandForecastReplenishmentRun $existing,
        int $companyId,
        int $branchId,
        string $targetType,
    ): array {
        if ((int) $existing->company_id !== $companyId
            || (int) $existing->branch_id !== $branchId
            || $existing->target_type !== $targetType) {
            throw ApiErrorException::translated(
                409,
                'demand_forecast.idempotency_key_conflict',
                'demand_forecast.idempotency_key_conflict',
            );
        }

        $existing->load(['branch', 'purchaseRequest', 'purchaseRfq']);

        $document = $existing->target_type === DemandForecastReplenishmentRun::TARGET_PURCHASE_REQUEST
            ? $existing->purchaseRequest
            : $existing->purchaseRfq;

        return [
            'run' => $existing,
            'document' => $document,
            'idempotent_replay' => true,
        ];
    }

    private function resolveTargetType(mixed $value): string
    {
        $target = is_string($value) ? trim($value) : '';

        if (! in_array($target, DemandForecastReplenishmentRun::TARGETS, true)) {
            throw ValidationException::withMessages([
                'target_type' => __('demand_forecast.invalid_target_type'),
            ]);
        }

        return $target;
    }

    private function resolveIdempotencyKey(mixed $value): string
    {
        if ($value === null || $value === '') {
            return (string) Str::ulid();
        }

        if (! is_string($value)) {
            throw ValidationException::withMessages([
                'idempotency_key' => __('demand_forecast.invalid_idempotency_key'),
            ]);
        }

        $key = trim($value);

        if ($key === '' || strlen($key) > 191) {
            throw ValidationException::withMessages([
                'idempotency_key' => __('demand_forecast.invalid_idempotency_key'),
            ]);
        }

        return $key;
    }

    private function resolveBranch(int $branchId, int $companyId): Branch
    {
        $branch = Branch::query()->whereKey($branchId)->first(['id', 'ulid', 'name', 'company_id']);

        if ($branch === null) {
            throw ValidationException::withMessages([
                'branch_id' => __('demand_forecast.invalid_branch'),
            ]);
        }

        $branchCompanyId = $branch->company_id !== null
            ? (int) $branch->company_id
            : AssignsCompanyId::defaultCompanyId();

        if ($branchCompanyId !== null && $branchCompanyId !== $companyId) {
            throw $this->scopeForbidden();
        }

        return $branch;
    }

    private function assertActorBranchScope(?User $actor, int $companyId, int $branchId): void
    {
        if ($actor === null) {
            return;
        }

        $allowedBranchId = $this->branchScope->resolve($actor, null, false, $companyId);

        if ($allowedBranchId !== null && $allowedBranchId !== $branchId) {
            throw $this->scopeForbidden();
        }
    }

    /**
     * @return list<array{
     *     product_id: int,
     *     unit_id: int|null,
     *     quantity: string,
     *     notes: string|null,
     *     description: string|null,
     *     estimated_unit_price: string|null,
     *     target_unit_price: string|null
     * }>
     */
    private function normalizeRawItems(mixed $rawItems, string $targetType): array
    {
        if (! is_array($rawItems) || $rawItems === []) {
            throw ValidationException::withMessages([
                'items' => __('demand_forecast.invalid_items'),
            ]);
        }

        $items = array_values($rawItems);

        if (count($items) > 200) {
            throw ValidationException::withMessages([
                'items' => __('demand_forecast.invalid_items'),
            ]);
        }

        $scale = $targetType === DemandForecastReplenishmentRun::TARGET_PURCHASE_REQUEST ? 2 : 4;
        $normalized = [];

        foreach ($items as $index => $item) {
            if (! is_array($item)) {
                throw ValidationException::withMessages([
                    "items.{$index}" => __('demand_forecast.invalid_items'),
                ]);
            }

            $productId = $this->requiredPositiveInt($item['product_id'] ?? null, "items.{$index}.product_id", 'demand_forecast.invalid_product');
            $unitId = $this->optionalPositiveInt($item['unit_id'] ?? null, "items.{$index}.unit_id", 'demand_forecast.invalid_unit');
            $quantity = $this->normalizeQuantity($item['quantity'] ?? null, "items.{$index}.quantity", $scale);

            $normalized[] = [
                'product_id' => $productId,
                'unit_id' => $unitId,
                'quantity' => $quantity,
                'notes' => $this->optionalString($item['notes'] ?? null),
                'description' => $this->optionalString($item['description'] ?? null),
                'estimated_unit_price' => $this->optionalPrice($item['estimated_unit_price'] ?? null, "items.{$index}.estimated_unit_price"),
                'target_unit_price' => $this->optionalPrice($item['target_unit_price'] ?? null, "items.{$index}.target_unit_price"),
            ];
        }

        return $normalized;
    }

    /**
     * @param  list<array{
     *     product_id: int,
     *     unit_id: int|null,
     *     quantity: string,
     *     notes: string|null,
     *     description: string|null,
     *     estimated_unit_price: string|null,
     *     target_unit_price: string|null
     * }>  $rawItems
     * @param  array<string, mixed>  $payload
     * @return array{
     *     items: list<array{
     *         product_id: int,
     *         unit_id: int,
     *         quantity: string,
     *         notes: string|null,
     *         description: string,
     *         estimated_unit_price: string|null,
     *         target_unit_price: string|null
     *     }>,
     *     warehouse_id: int|null,
     *     department_id: int|null,
     *     supplier_ids: list<int>,
     *     needed_by_date: string|null,
     *     notes: string|null,
     *     total_qty: string
     * }
     */
    private function resolveReferences(
        array $payload,
        array $rawItems,
        string $targetType,
        int $companyId,
        int $branchId,
    ): array {
        $warehouseId = $this->optionalPositiveInt($payload['warehouse_id'] ?? null, 'warehouse_id', 'demand_forecast.invalid_warehouse');
        $this->assertWarehouseInScope($warehouseId, $companyId, $branchId);

        $departmentId = $this->optionalPositiveInt($payload['department_id'] ?? null, 'department_id', 'demand_forecast.invalid_department');

        if ($departmentId !== null && ! Department::query()->whereKey($departmentId)->exists()) {
            throw ValidationException::withMessages([
                'department_id' => __('demand_forecast.invalid_department'),
            ]);
        }

        $supplierIds = $this->normalizeSupplierIds($payload['supplier_ids'] ?? []);
        $this->assertSuppliersInScope($supplierIds, $companyId, $branchId);

        $productIds = array_values(array_unique(array_column($rawItems, 'product_id')));
        $products = $this->loadVisibleProducts($productIds, $companyId, $branchId);
        $this->assertUnitsInScope($rawItems, $companyId);

        $scale = $targetType === DemandForecastReplenishmentRun::TARGET_PURCHASE_REQUEST ? 2 : 4;
        $aggregated = [];

        foreach ($rawItems as $index => $item) {
            $product = $products[$item['product_id']] ?? null;

            if ($product === null) {
                throw ValidationException::withMessages([
                    "items.{$index}.product_id" => __('demand_forecast.invalid_product'),
                ]);
            }

            $unitId = $item['unit_id'] ?? (int) $product->unit_id;
            $key = (string) $item['product_id'];

            if (isset($aggregated[$key])) {
                if ($aggregated[$key]['unit_id'] !== $unitId) {
                    throw ValidationException::withMessages([
                        "items.{$index}.unit_id" => __('demand_forecast.invalid_unit'),
                    ]);
                }

                $aggregated[$key]['quantity'] = BcMath::round(
                    bcadd($aggregated[$key]['quantity'], $item['quantity'], 4),
                    $scale,
                );
                $aggregated[$key]['notes'] = $this->mergeNotes($aggregated[$key]['notes'], $item['notes']);

                continue;
            }

            $estimatedUnitPrice = $item['estimated_unit_price'];

            if ($estimatedUnitPrice === null && $targetType === DemandForecastReplenishmentRun::TARGET_PURCHASE_REQUEST) {
                $estimatedUnitPrice = (string) ($product->cost ?? '0');
            }

            $aggregated[$key] = [
                'product_id' => $item['product_id'],
                'unit_id' => $unitId,
                'quantity' => $item['quantity'],
                'notes' => $item['notes'],
                'description' => $item['description'] ?? (string) $product->name,
                'estimated_unit_price' => $estimatedUnitPrice,
                'target_unit_price' => $item['target_unit_price'],
            ];
        }

        $totalQty = '0.0000';

        foreach ($aggregated as $item) {
            $totalQty = bcadd($totalQty, $item['quantity'], 4);
        }

        $neededByDate = $this->normalizeNeededByDate($payload['needed_by_date'] ?? null);
        $notes = $this->optionalString($payload['notes'] ?? null);

        return [
            'items' => array_values($aggregated),
            'warehouse_id' => $warehouseId,
            'department_id' => $departmentId,
            'supplier_ids' => $supplierIds,
            'needed_by_date' => $neededByDate,
            'notes' => $notes,
            'total_qty' => bcadd($totalQty, '0', 4),
        ];
    }

    private function assertWarehouseInScope(?int $warehouseId, int $companyId, int $branchId): void
    {
        if ($warehouseId === null) {
            return;
        }

        $warehouse = Warehouse::query()->whereKey($warehouseId)->first(['id', 'branch_id', 'company_id']);

        if ($warehouse === null) {
            throw ValidationException::withMessages([
                'warehouse_id' => __('demand_forecast.invalid_warehouse'),
            ]);
        }

        $warehouseCompanyId = $warehouse->company_id !== null
            ? (int) $warehouse->company_id
            : ($warehouse->branch_id !== null
                ? (Branch::query()->whereKey($warehouse->branch_id)->value('company_id') ?? AssignsCompanyId::defaultCompanyId())
                : AssignsCompanyId::defaultCompanyId());

        if ($warehouseCompanyId !== null && (int) $warehouseCompanyId !== $companyId) {
            throw $this->scopeForbidden();
        }

        if ($warehouse->branch_id === null || (int) $warehouse->branch_id !== $branchId) {
            throw $this->scopeForbidden();
        }
    }

    /**
     * @return list<int>
     */
    private function normalizeSupplierIds(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        if (! is_array($value)) {
            throw ValidationException::withMessages([
                'supplier_ids' => __('demand_forecast.invalid_supplier'),
            ]);
        }

        $ids = [];

        foreach (array_values($value) as $index => $rawId) {
            $id = $this->requiredPositiveInt($rawId, "supplier_ids.{$index}", 'demand_forecast.invalid_supplier');

            if (! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * @param  list<int>  $supplierIds
     */
    private function assertSuppliersInScope(array $supplierIds, int $companyId, int $branchId): void
    {
        if ($supplierIds === []) {
            return;
        }

        $suppliers = Supplier::query()
            ->whereIn('id', $supplierIds)
            ->get(['id', 'branch_id', 'company_id'])
            ->keyBy('id');

        $ownedQuery = Supplier::query()->whereIn('id', $supplierIds);
        CompanyQueryScope::apply($ownedQuery, $companyId);
        $ownedIds = array_flip($ownedQuery->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all());

        foreach ($supplierIds as $index => $supplierId) {
            $supplier = $suppliers->get($supplierId);

            if ($supplier !== null && ! isset($ownedIds[$supplierId])) {
                throw $this->scopeForbidden();
            }

            if ($supplier === null) {
                throw ValidationException::withMessages([
                    "supplier_ids.{$index}" => __('demand_forecast.invalid_supplier'),
                ]);
            }

            if ($supplier->branch_id !== null && (int) $supplier->branch_id !== $branchId) {
                throw $this->scopeForbidden();
            }
        }
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, Product>
     */
    private function loadVisibleProducts(array $productIds, int $companyId, int $branchId): array
    {
        $all = Product::query()
            ->whereIn('id', $productIds)
            ->get(['id', 'name', 'unit_id', 'branch_id', 'cost'])
            ->keyBy('id');

        $visibleIds = array_flip(
            Product::query()
                ->visibleToCompany($companyId)
                ->whereIn('id', $productIds)
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all(),
        );

        foreach ($productIds as $productId) {
            if ($all->has($productId) && ! isset($visibleIds[$productId])) {
                throw $this->scopeForbidden();
            }
        }

        $products = [];

        foreach ($all as $product) {
            if ($product->branch_id !== null && (int) $product->branch_id !== $branchId) {
                throw $this->scopeForbidden();
            }

            $products[(int) $product->id] = $product;
        }

        return $products;
    }

    /**
     * @param  list<array{product_id: int, unit_id: int|null}>  $rawItems
     */
    private function assertUnitsInScope(array $rawItems, int $companyId): void
    {
        $unitIds = array_values(array_unique(array_filter(
            array_map(static fn (array $item): ?int => $item['unit_id'], $rawItems),
            static fn (?int $id): bool => $id !== null,
        )));

        if ($unitIds === []) {
            return;
        }

        $units = Unit::query()
            ->whereIn('id', $unitIds)
            ->get(['id', 'company_id'])
            ->keyBy('id');

        foreach ($rawItems as $index => $item) {
            if ($item['unit_id'] === null) {
                continue;
            }

            $unit = $units->get($item['unit_id']);

            if ($unit !== null && $unit->company_id !== null && (int) $unit->company_id !== $companyId) {
                throw $this->scopeForbidden();
            }

            if ($unit === null) {
                throw ValidationException::withMessages([
                    "items.{$index}.unit_id" => __('demand_forecast.invalid_unit'),
                ]);
            }
        }
    }

    /**
     * @param  array{
     *     items: list<array{
     *         product_id: int,
     *         unit_id: int,
     *         quantity: string,
     *         notes: string|null,
     *         description: string,
     *         estimated_unit_price: string|null,
     *         target_unit_price: string|null
     *     }>,
     *     warehouse_id: int|null,
     *     department_id: int|null,
     *     supplier_ids: list<int>,
     *     needed_by_date: string|null,
     *     notes: string|null,
     *     total_qty: string
     * }  $resolved
     */
    private function createPurchaseRequest(
        array $resolved,
        int $companyId,
        int $branchId,
        ?User $actor,
        Carbon $today,
    ): PurchaseRequest {
        $requestedBy = $actor !== null
            ? Employee::query()->where('user_id', $actor->id)->value('id')
            : null;

        $purchaseRequest = PurchaseRequest::query()->create([
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'department_id' => $resolved['department_id'],
            'requested_by' => $requestedBy !== null ? (int) $requestedBy : null,
            'request_date' => $today->toDateString(),
            'required_date' => $resolved['needed_by_date'],
            'priority' => 'normal',
            'status' => PurchaseRequest::STATUS_DRAFT,
            'notes' => $resolved['notes'],
            'created_by' => $actor?->id,
        ]);

        $purchaseRequest->update([
            'pr_number' => $this->numbers->execute(
                documentType: 'purchase_request',
                prefix: 'PR',
                branchId: $branchId,
                date: $today,
                companyId: $companyId,
                existingModel: PurchaseRequest::class,
                numberColumn: 'pr_number',
            ),
        ]);

        $items = array_map(static fn (array $item): array => [
            'product_id' => $item['product_id'],
            'unit_id' => $item['unit_id'],
            'quantity' => $item['quantity'],
            'estimated_unit_price' => $item['estimated_unit_price'],
            'notes' => $item['notes'],
        ], $resolved['items']);

        $this->syncRequestItems->execute($purchaseRequest, $items);
        $this->budgetChecker->evaluateForDocument($purchaseRequest);

        return $purchaseRequest->refresh();
    }

    /**
     * @param  array{
     *     items: list<array{
     *         product_id: int,
     *         unit_id: int,
     *         quantity: string,
     *         notes: string|null,
     *         description: string,
     *         estimated_unit_price: string|null,
     *         target_unit_price: string|null
     *     }>,
     *     warehouse_id: int|null,
     *     department_id: int|null,
     *     supplier_ids: list<int>,
     *     needed_by_date: string|null,
     *     notes: string|null,
     *     total_qty: string
     * }  $resolved
     */
    private function createPurchaseRfq(
        array $resolved,
        int $companyId,
        int $branchId,
        Branch $branch,
        ?User $actor,
        Carbon $today,
    ): PurchaseRfq {
        $items = array_map(static fn (array $item): array => [
            'product_id' => $item['product_id'],
            'unit_id' => $item['unit_id'],
            'description' => $item['description'],
            'quantity' => $item['quantity'],
            'target_unit_price' => $item['target_unit_price'],
            'notes' => $item['notes'],
        ], $resolved['items']);

        $suppliers = $resolved['supplier_ids'] === []
            ? null
            : array_map(static fn (int $id): array => ['supplier_id' => $id], $resolved['supplier_ids']);

        $title = Str::limit('Demand forecast replenishment ' . $branch->name . ' ' . $today->toDateString(), 255, '');

        return $this->createRfq->execute([
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'title' => $title,
            'currency_code' => 'IDR',
            'due_date' => $resolved['needed_by_date'] ?? $today->copy()->addDays(7)->toDateString(),
            'notes' => $resolved['notes'],
            'created_by' => $actor?->id,
            'updated_by' => $actor?->id,
        ], $items, $suppliers);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{
     *     items: list<array<string, mixed>>,
     *     warehouse_id: int|null,
     *     department_id: int|null,
     *     supplier_ids: list<int>,
     *     needed_by_date: string|null,
     *     notes: string|null,
     *     total_qty: string
     * }  $resolved
     * @return array<string, mixed>
     */
    private function forecastParams(array $payload, array $resolved, int $branchId): array
    {
        $params = [
            'branch_id' => $branchId,
            'as_of_date' => now()->toDateString(),
        ];

        if ($resolved['warehouse_id'] !== null) {
            $params['warehouse_id'] = $resolved['warehouse_id'];
        }

        if ($resolved['department_id'] !== null) {
            $params['department_id'] = $resolved['department_id'];
        }

        if ($resolved['supplier_ids'] !== []) {
            $params['supplier_ids'] = $resolved['supplier_ids'];
        }

        if ($resolved['needed_by_date'] !== null) {
            $params['needed_by_date'] = $resolved['needed_by_date'];
        }

        foreach (['horizon_days', 'lookback_days', 'min_qty'] as $key) {
            if (isset($payload[$key]) && $payload[$key] !== '') {
                $params[$key] = $payload[$key];
            }
        }

        return $params;
    }

    private function normalizeQuantity(mixed $value, string $field, int $scale): string
    {
        $normalized = BcMath::normalizeDecimalString($value);

        if ($normalized === null || bccomp($normalized, '0', 4) <= 0) {
            throw ValidationException::withMessages([
                $field => __('demand_forecast.invalid_quantity'),
            ]);
        }

        $rounded = BcMath::round($normalized, $scale);

        if (bccomp($rounded, $scale === 2 ? '0.01' : '0.0001', 4) < 0) {
            throw ValidationException::withMessages([
                $field => __('demand_forecast.invalid_quantity'),
            ]);
        }

        return $rounded;
    }

    private function optionalPrice(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $normalized = BcMath::normalizeDecimalString($value);

        if ($normalized === null || bccomp($normalized, '0', 4) < 0) {
            throw ValidationException::withMessages([
                $field => __('demand_forecast.invalid_price'),
            ]);
        }

        return $normalized;
    }

    private function normalizeNeededByDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw ValidationException::withMessages([
                'needed_by_date' => __('demand_forecast.invalid_date'),
            ]);
        }

        $date = trim($value);

        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) !== 1) {
            throw ValidationException::withMessages([
                'needed_by_date' => __('demand_forecast.invalid_date'),
            ]);
        }

        $parsed = Carbon::parse($date);

        if ($parsed->toDateString() !== $date || $parsed->lt(Carbon::today())) {
            throw ValidationException::withMessages([
                'needed_by_date' => __('demand_forecast.invalid_date'),
            ]);
        }

        return $date;
    }

    private function optionalString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function mergeNotes(?string $existing, ?string $incoming): ?string
    {
        if ($incoming === null) {
            return $existing;
        }

        if ($existing === null) {
            return $incoming;
        }

        $parts = array_values(array_unique(array_filter(
            array_map('trim', explode(';', $existing . ';' . $incoming)),
            static fn (string $note): bool => $note !== '',
        )));

        return $parts === [] ? null : implode('; ', $parts);
    }

    private function requiredPositiveInt(mixed $value, string $field, string $messageKey): int
    {
        $id = $this->positiveInt($value);

        if ($id === null) {
            throw ValidationException::withMessages([
                $field => __($messageKey),
            ]);
        }

        return $id;
    }

    private function optionalPositiveInt(mixed $value, string $field, string $messageKey): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $id = $this->positiveInt($value);

        if ($id === null) {
            throw ValidationException::withMessages([
                $field => __($messageKey),
            ]);
        }

        return $id;
    }

    private function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value) && preg_match('/\A[1-9]\d{0,17}\z/', trim($value)) === 1) {
            return (int) trim($value);
        }

        return null;
    }

    private function scopeForbidden(): ApiErrorException
    {
        return ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
    }
}

<?php

namespace App\Http\Controllers\Manufacturing;

use App\Actions\Manufacturing\CancelProductionOrderAction;
use App\Actions\Manufacturing\CompleteProductionOrderAction;
use App\Actions\Manufacturing\IssueProductionOrderAction;
use App\Actions\Manufacturing\ProductionOrderGuard;
use App\Actions\Manufacturing\ReleaseProductionOrderAction;
use App\Actions\Manufacturing\ReverseProductionOrderAction;
use App\Actions\Manufacturing\SaveProductionOrderAction;
use App\Actions\Manufacturing\SubmitProductionOrderAction;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Manufacturing\ProductionOrderActionRequest;
use App\Http\Requests\Manufacturing\SaveProductionOrderRequest;
use App\Http\Resources\Manufacturing\ProductionOrderResource;
use App\Models\ProductionOrder;
use App\Support\Database\TransactionRetrier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Perintah produksi (T4B-PR3a, #1084). Rute memakai ULID; data dibatasi cabang (BranchScopeResolver).
 *
 * Cakupan cabang diperiksa SEBELUM validasi (anti-oracle 422 lintas cabang). Konsumsi stok (`issue`), output
 * (`complete`), dan pembalikan (`reverse`) memposting stok + jurnal secara atomik (T4B-PR3b, #1094).
 */
class ProductionOrderController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['bail', 'nullable', 'string', 'in:' . implode(',', [ProductionOrder::STATUS_DRAFT, ProductionOrder::STATUS_RELEASED, ProductionOrder::STATUS_IN_PROGRESS, ProductionOrder::STATUS_COMPLETED, ProductionOrder::STATUS_CANCELLED])],
            'product_id' => ['bail', 'nullable', 'integer'],
            'branch_id' => ['bail', 'nullable', 'integer'],
            'source_warehouse_id' => ['bail', 'nullable', 'integer'],
            'target_warehouse_id' => ['bail', 'nullable', 'integer'],
            'sales_order_id' => ['bail', 'nullable', 'integer'],
            'per_page' => ['bail', 'nullable', 'integer'],
        ]);

        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $search = $request->input('search');

        $query = ProductionOrder::query()
            ->with(ProductionOrder::RESOURCE_RELATIONS)
            ->when($scopedBranchId !== null, fn ($builder) => $builder->where('branch_id', $scopedBranchId));

        foreach (['status', 'product_id', 'source_warehouse_id', 'target_warehouse_id', 'sales_order_id'] as $filter) {
            $query->when($request->filled($filter), fn ($builder) => $builder->where($filter, $request->input($filter)));
        }

        $orders = $query
            ->when(is_string($search) && $search !== '', function ($builder) use ($search) {
                $like = '%' . addcslashes($search, '%_\\') . '%';

                $builder->where(fn ($inner) => $inner->where('order_number', 'like', $like)
                    ->orWhereHas('product', fn ($product) => $product->where('name', 'like', $like)->orWhere('code', 'like', $like)));
            })
            ->orderByDesc('id')
            ->paginate($perPage);

        return ProductionOrderResource::collection($orders)->response();
    }

    public function show(ProductionOrder $productionOrder): JsonResponse
    {
        $this->ensureInScope($productionOrder);

        return $this->present($productionOrder);
    }

    public function store(Request $request, SaveProductionOrderAction $action): JsonResponse
    {
        $scopedBranchId = $this->resolveBranchScope(null);
        $requestedBranchId = $this->intOrNull($request->input('branch_id'));
        $this->ensureTargetBranchAllowed($requestedBranchId, $scopedBranchId);

        $branchId = $scopedBranchId ?? $requestedBranchId;

        if ($branchId === null) {
            // Pengguna tanpa batasan cabang wajib memilih cabang: biarkan aturan `required` standar membalas 422.
            $request->validate(['branch_id' => ['required']]);
        }

        $data = SaveProductionOrderRequest::validate($request, null, $branchId);

        return $this->present($action->create($data, (int) $branchId), 201);
    }

    public function update(Request $request, ProductionOrder $productionOrder, SaveProductionOrderAction $action): JsonResponse
    {
        $this->ensureInScope($productionOrder);

        $data = SaveProductionOrderRequest::validate($request, $productionOrder);

        return $this->present($action->update($productionOrder, $data));
    }

    public function destroy(ProductionOrder $productionOrder, ProductionOrderGuard $guard): JsonResponse
    {
        $this->ensureInScope($productionOrder);

        // Kunci baris agar submit/release bersamaan tidak meninggalkan ApprovalRequest yatim.
        return TransactionRetrier::run(function () use ($productionOrder, $guard): JsonResponse {
            /** @var ProductionOrder $locked */
            $locked = ProductionOrder::query()->lockForUpdate()->findOrFail($productionOrder->id);
            $guard->assertEditable($locked);

            return $this->destroyModel($locked);
        }, 'concurrency.conflict');
    }

    public function submit(ProductionOrder $productionOrder, SubmitProductionOrderAction $action): JsonResponse
    {
        $this->ensureInScope($productionOrder);

        return $this->present($action->execute($productionOrder));
    }

    public function release(ProductionOrder $productionOrder, ReleaseProductionOrderAction $action): JsonResponse
    {
        $this->ensureInScope($productionOrder);

        return $this->present($action->execute($productionOrder, (int) Auth::id()));
    }

    public function cancel(ProductionOrder $productionOrder, CancelProductionOrderAction $action): JsonResponse
    {
        $this->ensureInScope($productionOrder);

        return $this->present($action->execute($productionOrder));
    }

    public function issue(Request $request, ProductionOrder $productionOrder, IssueProductionOrderAction $action): JsonResponse
    {
        $this->ensureInScope($productionOrder);

        $data = ProductionOrderActionRequest::issue($request, $productionOrder);

        return $this->present($action->execute($productionOrder, $data['issue_date'], $data['items'] ?? []));
    }

    public function complete(Request $request, ProductionOrder $productionOrder, CompleteProductionOrderAction $action): JsonResponse
    {
        $this->ensureInScope($productionOrder);

        $data = ProductionOrderActionRequest::complete($request);

        return $this->present($action->execute(
            $productionOrder,
            $data['completion_date'],
            $data['quantity_completed'],
            $data['quantity_scrapped'] ?? null,
            $data['overhead_cost'] ?? null,
            $data['inbound_lot'] ?? null,
        ));
    }

    public function reverse(Request $request, ProductionOrder $productionOrder, ReverseProductionOrderAction $action): JsonResponse
    {
        $this->ensureInScope($productionOrder);

        $data = ProductionOrderActionRequest::reverse($request);

        return $this->present($action->execute($productionOrder, $data['reversal_date'], $data['reason']));
    }

    private function ensureInScope(ProductionOrder $order): void
    {
        $this->ensureRecordInAllowedBranch($order->branch_id, $this->resolveBranchScope(null));
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_scalar($value) && ! is_bool($value) && is_numeric($value) ? (int) $value : null;
    }

    private function present(ProductionOrder $order, int $status = 200): JsonResponse
    {
        $order->refresh()->load(ProductionOrder::RESOURCE_RELATIONS);

        return (new ProductionOrderResource($order))->response()->setStatusCode($status);
    }
}

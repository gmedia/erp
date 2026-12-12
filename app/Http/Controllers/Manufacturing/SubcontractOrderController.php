<?php

namespace App\Http\Controllers\Manufacturing;

use App\Actions\Manufacturing\CancelSubcontractOrderAction;
use App\Actions\Manufacturing\CreateSubcontractOrderAction;
use App\Actions\Manufacturing\IssueSubcontractComponentsAction;
use App\Actions\Manufacturing\ReceiveSubcontractFinishedGoodsAction;
use App\Actions\Manufacturing\ReleaseSubcontractOrderAction;
use App\Actions\Manufacturing\UpdateSubcontractOrderAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Manufacturing\IssueSubcontractComponentsRequest;
use App\Http\Requests\Manufacturing\ReceiveSubcontractFinishedGoodsRequest;
use App\Http\Requests\Manufacturing\SaveSubcontractOrderRequest;
use App\Http\Resources\Manufacturing\SubcontractGoodsReceiptResource;
use App\Http\Resources\Manufacturing\SubcontractOrderResource;
use App\Models\SubcontractOrder;
use App\Support\Access\BranchScopeResolver;
use App\Support\Company\CompanyQueryScope;
use App\Support\Database\TransactionRetrier;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Pesanan subkontrak (T6B-PR5, #1343). Rute memakai ULID; data dibatasi perusahaan + cabang.
 *
 * Cakupan record diperiksa SEBELUM validasi/aksi (anti-IDOR: record perusahaan/cabang lain selalu 404,
 * bukan 422 yang membocorkan keberadaan). Mutasi memakai action transaksional yang mengunci baris.
 */
class SubcontractOrderController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope {
        getMiddleware as private companyScopeGetMiddleware;
    }

    /**
     * Endpoint penerimaan memakai validasi cakupan payload berbasis Action (422 seragam untuk
     * produk/gudang/lot/bin di luar cakupan), sehingga middleware payload perusahaan bawaan trait
     * tidak dipakai di sana. Otorisasi record route-bound tetap dilakukan di controller SEBELUM
     * validasi lewat {@see ensureInScope()} (404 seragam), jadi anti-IDOR tidak berubah.
     *
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        if (request()->route()?->getActionMethod() === 'receive') {
            return [];
        }

        return $this->companyScopeGetMiddleware();
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search' => ['bail', 'nullable', 'string', 'max:100'],
            'status' => ['bail', 'nullable', 'string', 'in:' . implode(',', array_keys(SubcontractOrder::TRANSITIONS))],
            'supplier_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'bill_of_material_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'production_order_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'branch_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'per_page' => ['bail', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $activeCompanyId = $this->activeCompanyId($request);
        $companyBranchIds = app(BranchScopeResolver::class)->allowedBranchIds(Auth::user(), $activeCompanyId);
        $search = $request->input('search');

        $query = SubcontractOrder::query()
            ->tap(fn ($builder) => CompanyQueryScope::apply($builder, $activeCompanyId))
            ->with(SubcontractOrder::RESOURCE_RELATIONS)
            ->whereIn('branch_id', $companyBranchIds)
            ->when($scopedBranchId !== null, fn ($builder) => $builder->where('branch_id', $scopedBranchId));

        foreach (['status', 'supplier_id', 'bill_of_material_id', 'production_order_id'] as $filter) {
            $query->when($request->filled($filter), fn ($builder) => $builder->where($filter, $request->input($filter)));
        }

        $orders = $query
            ->when(is_string($search) && $search !== '', function ($builder) use ($search) {
                $like = '%' . addcslashes($search, '%_\\') . '%';

                $builder->where(fn ($inner) => $inner->where('order_number', 'like', $like)
                    ->orWhereHas('supplier', fn ($supplier) => $supplier->where('name', 'like', $like)));
            })
            ->orderByDesc('id')
            ->paginate($perPage);

        return SubcontractOrderResource::collection($orders)
            ->additional(['summary' => $this->summary($activeCompanyId, $scopedBranchId, $companyBranchIds)])
            ->response();
    }

    public function show(Request $request, SubcontractOrder $subcontractOrder): JsonResponse
    {
        $this->ensureInScope($request, $subcontractOrder);

        return $this->present($subcontractOrder);
    }

    public function store(Request $request, CreateSubcontractOrderAction $action): JsonResponse
    {
        $scopedBranchId = $this->resolveBranchScope(null);
        $requestedBranchId = $this->intOrNull($request->input('branch_id'));
        $this->ensureTargetBranchAllowed($requestedBranchId, $scopedBranchId);

        $activeCompanyId = $this->activeCompanyId($request);
        $branchId = $scopedBranchId ?? $requestedBranchId;
        $branchId = app(BranchScopeResolver::class)->constrainToCompany($branchId, $activeCompanyId);

        if ($branchId === null) {
            $request->validate(['branch_id' => ['required']]);
        }

        $data = SaveSubcontractOrderRequest::validate($request, null, (int) $branchId, $activeCompanyId);

        return $this->present($action->execute($data, (int) $branchId, $activeCompanyId), 201);
    }

    public function update(Request $request, SubcontractOrder $subcontractOrder, UpdateSubcontractOrderAction $action): JsonResponse
    {
        $this->ensureInScope($request, $subcontractOrder);

        $data = SaveSubcontractOrderRequest::validate(
            $request,
            $subcontractOrder,
            $subcontractOrder->branch_id,
            $subcontractOrder->company_id,
        );

        return $this->present($action->execute($subcontractOrder, $data));
    }

    public function destroy(Request $request, SubcontractOrder $subcontractOrder): JsonResponse
    {
        $this->ensureInScope($request, $subcontractOrder);

        return TransactionRetrier::run(function () use ($subcontractOrder): JsonResponse {
            /** @var SubcontractOrder $locked */
            $locked = SubcontractOrder::query()->lockForUpdate()->findOrFail($subcontractOrder->id);

            $this->assertDeletable($locked);

            return $this->destroyModel($locked);
        }, 'concurrency.conflict');
    }

    public function release(Request $request, SubcontractOrder $subcontractOrder, ReleaseSubcontractOrderAction $action): JsonResponse
    {
        $this->ensureInScope($request, $subcontractOrder);

        return $this->present($action->execute($subcontractOrder));
    }

    public function issue(
        Request $request,
        SubcontractOrder $subcontractOrder,
        IssueSubcontractComponentsAction $action,
    ): JsonResponse {
        $this->ensureInScope($request, $subcontractOrder);

        $data = IssueSubcontractComponentsRequest::validate($request, $subcontractOrder);

        return $this->present($action->execute($subcontractOrder, $data['issued_at'], $data['components']));
    }

    public function cancel(Request $request, SubcontractOrder $subcontractOrder, CancelSubcontractOrderAction $action): JsonResponse
    {
        $this->ensureInScope($request, $subcontractOrder);

        return $this->present($action->execute($subcontractOrder));
    }

    public function receive(
        Request $request,
        SubcontractOrder $subcontractOrder,
        ReceiveSubcontractFinishedGoodsAction $action,
    ): JsonResponse {
        $this->ensureInScope($request, $subcontractOrder);

        $data = ReceiveSubcontractFinishedGoodsRequest::validate($request, $subcontractOrder);
        $receipt = $action->execute($subcontractOrder, $data);
        $receipt->load(['subcontractOrder', 'warehouse', 'items.product', 'items.unit']);

        return (new SubcontractGoodsReceiptResource($receipt))->response()->setStatusCode(201);
    }

    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    private function assertDeletable(SubcontractOrder $order): void
    {
        if ($order->goodsReceipts()->exists()) {
            throw ApiErrorException::translated(
                422,
                'manufacturing.subcontract_order_has_goods_receipts',
                'manufacturing.subcontract_order_has_goods_receipts',
            );
        }

        if ($order->items()->exists()) {
            throw ApiErrorException::translated(
                422,
                'manufacturing.subcontract_order_has_items',
                'manufacturing.subcontract_order_has_items',
            );
        }

        if ($order->componentIssues()->exists()) {
            throw ApiErrorException::translated(
                422,
                'manufacturing.subcontract_order_has_component_issues',
                'manufacturing.subcontract_order_has_component_issues',
            );
        }
    }

    /**
     * @param  list<int>  $companyBranchIds
     * @return array{total: int, draft: int, issued: int, in_progress: int, completed: int, cancelled: int}
     */
    private function summary(int $activeCompanyId, ?int $scopedBranchId, array $companyBranchIds): array
    {
        $byStatus = SubcontractOrder::query()
            ->tap(fn ($builder) => CompanyQueryScope::apply($builder, $activeCompanyId))
            ->whereIn('branch_id', $companyBranchIds)
            ->when($scopedBranchId !== null, fn ($builder) => $builder->where('branch_id', $scopedBranchId))
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'total' => (int) $byStatus->sum(),
            'draft' => (int) ($byStatus[SubcontractOrder::STATUS_DRAFT] ?? 0),
            'issued' => (int) ($byStatus[SubcontractOrder::STATUS_ISSUED] ?? 0),
            'in_progress' => (int) ($byStatus[SubcontractOrder::STATUS_IN_PROGRESS] ?? 0),
            'completed' => (int) ($byStatus[SubcontractOrder::STATUS_COMPLETED] ?? 0),
            'cancelled' => (int) ($byStatus[SubcontractOrder::STATUS_CANCELLED] ?? 0),
        ];
    }

    /**
     * Perusahaan aktif + cabang yang diizinkan. Setiap ketidakcocokan menjadi 404 seragam (anti-oracle)
     * dan diperiksa SEBELUM validasi aksi.
     */
    private function ensureInScope(Request $request, SubcontractOrder $order): void
    {
        $this->ensureRecordInAllowedBranch($order->branch_id, $this->resolveBranchScope(null));

        $activeCompanyId = app(CompanyScopeResolver::class)->resolve($request);

        if ($activeCompanyId === null) {
            return;
        }

        $orderCompanyId = $order->company_id ?? $order->branch?->company_id;

        if ($orderCompanyId === null || (int) $orderCompanyId !== $activeCompanyId) {
            throw new NotFoundHttpException;
        }

        $allowedBranchIds = app(BranchScopeResolver::class)->allowedBranchIds(Auth::user(), $activeCompanyId);

        if ($order->branch_id === null || ! in_array((int) $order->branch_id, $allowedBranchIds, true)) {
            throw new NotFoundHttpException;
        }
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_scalar($value) && ! is_bool($value) && is_numeric($value) ? (int) $value : null;
    }

    private function present(SubcontractOrder $order, int $status = 200): JsonResponse
    {
        $order->refresh()->load(SubcontractOrder::RESOURCE_RELATIONS);

        return (new SubcontractOrderResource($order))->response()->setStatusCode($status);
    }
}

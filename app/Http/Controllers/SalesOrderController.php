<?php

namespace App\Http\Controllers;

use App\Actions\SalesOrders\BillSalesOrderMilestoneAction;
use App\Actions\SalesOrders\BillSalesOrderServiceItemsAction;
use App\Actions\SalesOrders\ConfirmSalesOrderAction;
use App\Actions\SalesOrders\StoreSalesOrderAction;
use App\Http\Controllers\Concerns\DeletesOnlyDraftDocuments;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Requests\SalesOrders\StoreSalesOrderRequest;
use App\Http\Requests\SalesOrders\UpdateSalesOrderRequest;
use App\Http\Resources\SalesOrderResource;
use App\Models\SalesOrder;
use App\Models\SalesOrderBillingMilestone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Pesanan penjualan O2C (T1B-PR6). URL publik memakai `ulid` (Rule 10).
 *
 * Keamanan:
 * - Record di luar cabang -> 404 (tanpa membocorkan keberadaan record cabang lain), termasuk untuk
 *   confirm, cancel, create-invoice, dan bill milestone.
 * - Milestone dicari hanya di dalam SO induk (scoped), bukan dengan id mentah.
 * - Filter index memakai is_string() dan (int) cast; tidak ada id yang diterima apa adanya.
 * - Override batas kredit hanya bila pengguna memegang `sales_order.override_credit` (403 bila tidak).
 */
class SalesOrderController extends Controller
{
    use DeletesOnlyDraftDocuments;
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchScope($request->integer('branch_id') ?: null);

        $status = $request->query('status');
        $search = $request->query('search');

        $orders = SalesOrder::query()
            ->with(SalesOrderResource::RELATIONS)
            ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId))
            ->when(is_string($status) && $status !== '', fn ($q) => $q->where('status', $status))
            ->when($request->integer('customer_id'), fn ($q, $id) => $q->where('customer_id', (int) $id))
            ->when(is_string($search) && $search !== '', function ($q) use ($search) {
                $term = '%' . addcslashes($search, '%_\\') . '%';
                $q->where(fn ($sub) => $sub
                    ->where('order_number', 'like', $term)
                    ->orWhere('notes', 'like', $term));
            })
            ->orderByDesc('order_date')
            ->orderByDesc('id')
            ->paginate($perPage);

        return SalesOrderResource::collection($orders)->response();
    }

    public function store(StoreSalesOrderRequest $request, StoreSalesOrderAction $action): JsonResponse
    {
        $validated = $request->validated();
        $items = $validated['items'];
        $milestones = $validated['milestones'] ?? [];
        unset($validated['items'], $validated['milestones']);

        $attributes = array_filter($validated, static fn ($value) => $value !== null);
        $attributes['branch_id'] = (int) $validated['branch_id'];
        $attributes['customer_id'] = (int) $validated['customer_id'];

        $order = $action->execute($attributes, $items, $milestones, $request->user()?->id);

        return $this->present($order, 201);
    }

    public function show(SalesOrder $sales_order): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_order->branch_id, $this->resolveBranchScope(null));

        return $this->present($sales_order);
    }

    public function update(UpdateSalesOrderRequest $request, SalesOrder $sales_order, StoreSalesOrderAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_order->branch_id, $this->resolveBranchScope(null));

        if ($sales_order->status !== SalesOrder::STATUS_DRAFT) {
            return response()->json(['message' => __('sales_orders.only_draft_editable')], 422);
        }

        $validated = $request->validated();
        $items = $validated['items'];
        $milestones = $validated['milestones'] ?? [];
        unset($validated['items'], $validated['milestones']);

        if (array_key_exists('branch_id', $validated)) {
            $this->ensureTargetBranchAllowed((int) $validated['branch_id'], $this->resolveBranchScope(null));
            $validated['branch_id'] = (int) $validated['branch_id'];
        }

        $sales_order->update(array_filter($validated, static fn ($value) => $value !== null));

        $action->replaceDraftLines($sales_order, $items, $milestones);

        return $this->present($sales_order->refresh());
    }

    public function destroy(SalesOrder $sales_order): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_order->branch_id, $this->resolveBranchScope(null));

        return $this->destroyDraftDocument($sales_order);
    }

    public function confirm(Request $request, SalesOrder $sales_order, ConfirmSalesOrderAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_order->branch_id, $this->resolveBranchScope(null));

        $override = $request->boolean('override_credit');

        if ($override && ! $this->userMayOverrideCredit()) {
            throw new AuthorizationException;
        }

        $order = $action->execute($sales_order, $request->user()?->id, $override);

        return $this->present($order);
    }

    public function cancel(SalesOrder $sales_order, ConfirmSalesOrderAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_order->branch_id, $this->resolveBranchScope(null));

        $order = $action->cancel($sales_order);

        return $this->present($order);
    }

    /**
     * Penagihan baris jasa/non-stok (mode standar). Tidak butuh DeliveryOrder.
     */
    public function createInvoice(Request $request, SalesOrder $sales_order, BillSalesOrderServiceItemsAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_order->branch_id, $this->resolveBranchScope(null));

        $invoice = $action->execute($sales_order, $request->user()?->id);

        return response()->json([
            'data' => [
                'id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'sales_order_id' => $invoice->sales_order_id,
                'grand_total' => $invoice->grand_total,
                'status' => $invoice->status,
            ],
            'sales_order' => (new SalesOrderResource($sales_order->refresh()->load(SalesOrderResource::RELATIONS)))->resolve(),
        ], 201);
    }

    /**
     * Penagihan satu termin milestone. Milestone dicari scoped ke SO induk.
     */
    public function billMilestone(
        Request $request,
        SalesOrder $sales_order,
        SalesOrderBillingMilestone $milestone,
        BillSalesOrderMilestoneAction $action,
    ): JsonResponse {
        $this->ensureRecordInAllowedBranch($sales_order->branch_id, $this->resolveBranchScope(null));

        $scoped = $sales_order->billingMilestones()->whereKey($milestone->getKey())->first();

        if ($scoped === null) {
            return response()->json(['message' => __('sales_orders.milestone_not_found')], 404);
        }

        $invoice = $action->execute($sales_order, $scoped, $request->user()?->id);

        return response()->json([
            'data' => [
                'id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'sales_order_id' => $invoice->sales_order_id,
                'sales_order_milestone_id' => $invoice->sales_order_milestone_id,
                'grand_total' => $invoice->grand_total,
                'status' => $invoice->status,
            ],
            'sales_order' => (new SalesOrderResource($sales_order->refresh()->load(SalesOrderResource::RELATIONS)))->resolve(),
        ], 201);
    }

    private function userMayOverrideCredit(): bool
    {
        return Auth::user()?->employee?->hasPermission('sales_order.override_credit') ?? false;
    }

    private function present(SalesOrder $order, int $status = 200): JsonResponse
    {
        $order->load(SalesOrderResource::RELATIONS);

        return (new SalesOrderResource($order))->response()->setStatusCode($status);
    }
}

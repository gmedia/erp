<?php

namespace App\Http\Controllers;

use App\Actions\DeliveryOrders\DeliverAndCancelDeliveryOrderAction;
use App\Actions\DeliveryOrders\DispatchDeliveryOrderAction;
use App\Actions\DeliveryOrders\SaveDeliveryOrderDraftAction;
use App\Actions\DocumentPdf\ExportBusinessDocumentPdfAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\DeletesOnlyDraftDocuments;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\RespondsWithDocumentPdf;
use App\Http\Requests\DeliveryOrders\SaveDeliveryOrderRequest;
use App\Http\Resources\DeliveryOrderResource;
use App\Models\DeliveryOrder;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\WarehousePickTask;
use App\Models\WarehousePickTaskAllocation;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Surat jalan O2C (T1B-PR7). URL publik memakai `ulid` (Rule 10).
 *
 * Otorisasi cabang:
 * - Cabang SO di luar cabang user -> 404 SEBELUM validasi payload (zero cross-branch 422 oracle).
 * - Record di luar cabang -> 404 (tidak membocorkan keberadaan record cabang lain).
 */
class DeliveryOrderController extends Controller
{
    use DeletesOnlyDraftDocuments;
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;
    use RespondsWithDocumentPdf;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchScope($request->integer('branch_id') ?: null);

        $companyId = $this->activeCompanyId($request);

        $deliveries = DeliveryOrder::query()
            ->with(['salesOrder', 'customer', 'branch', 'warehouse', 'company', 'journalEntry', 'items.product', 'items.unit'])
            ->tap(fn ($q) => CompanyQueryScope::apply($q, $companyId))
            ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId))
            ->when(is_string($request->input('status')) && $request->input('status') !== '', fn ($q) => $q->where('status', (string) $request->input('status')))
            ->when($request->integer('sales_order_id'), fn ($q, $id) => $q->where('sales_order_id', $id))
            ->when(filter_var($request->input('customer_id'), FILTER_VALIDATE_INT) !== false, fn ($q) => $q->where('customer_id', (int) $request->input('customer_id')))
            ->when(is_string($request->input('search')) && $request->input('search') !== '', function ($q) use ($request) {
                $term = '%' . addcslashes((string) $request->input('search'), '%_\\') . '%';
                $q->where(fn ($sub) => $sub
                    ->where('delivery_number', 'like', $term)
                    ->orWhere('driver_name', 'like', $term)
                    ->orWhere('tracking_number', 'like', $term));
            })
            ->orderByDesc('delivery_date')
            ->orderByDesc('id')
            ->paginate($perPage);

        return DeliveryOrderResource::collection($deliveries)->response();
    }

    public function store(Request $request, SaveDeliveryOrderDraftAction $action): JsonResponse
    {
        $salesOrderId = $request->input('sales_order_id');

        // Cek cabang SEBELUM validasi payload: SO cabang lain dan SO tak ada sama-sama 404.
        $salesOrder = is_numeric($salesOrderId)
            ? SalesOrder::query()->whereKey((int) $salesOrderId)->first()
            : null;

        $this->ensureRecordInAllowedBranch($salesOrder?->branch_id, $this->resolveBranchScope(null));

        if ($salesOrder === null) {
            abort(404);
        }

        $this->abortUnlessCompanyInScope($request, $salesOrder->company_id !== null ? (int) $salesOrder->company_id : $this->companyScopeResolver()->defaultCompanyId());

        $validated = $this->validatedPayload($request);
        $items = $validated['items'];
        unset($validated['items']);

        $delivery = $action->create($salesOrder, $validated, $items, $request->user()?->id);

        return $this->present($delivery, 201);
    }

    public function show(DeliveryOrder $delivery_order): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($delivery_order->branch_id, $this->resolveBranchScope(null));

        return $this->present($delivery_order);
    }

    public function update(Request $request, DeliveryOrder $delivery_order, SaveDeliveryOrderDraftAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($delivery_order->branch_id, $this->resolveBranchScope(null));

        $validated = $this->validatedPayload($request, partial: true);
        $items = $validated['items'] ?? null;
        unset($validated['items']);

        $delivery = $action->update($delivery_order, $validated, $items);

        return $this->present($delivery);
    }

    public function destroy(DeliveryOrder $delivery_order): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($delivery_order->branch_id, $this->resolveBranchScope(null));
        $this->guardNotInActivePickWave($delivery_order);

        return $this->destroyDraftDocument($delivery_order);
    }

    public function pdf(Request $request, DeliveryOrder $delivery_order, ExportBusinessDocumentPdfAction $action): Response
    {
        $this->ensureRecordInAllowedBranch($delivery_order->branch_id, $this->resolveBranchScope(null));

        return $this->documentPdfResponse($request, $action->execute($delivery_order));
    }

    /**
     * Pilihan SO untuk membuat surat jalan: hanya SO confirmed/partially_delivered pada cabang
     * yang diizinkan. Baca-saja; tidak mengubah SO.
     */
    public function salesOrderOptions(Request $request): JsonResponse
    {
        $scopedBranchId = $this->resolveBranchScope($request->integer('branch_id') ?: null);
        $companyId = $this->activeCompanyId($request);

        $search = is_string($request->input('search')) ? trim((string) $request->input('search')) : '';
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $orders = SalesOrder::query()
            ->with('customer:id,name')
            ->tap(fn ($q) => CompanyQueryScope::apply($q, $companyId))
            ->whereIn('status', [SalesOrder::STATUS_CONFIRMED, SalesOrder::STATUS_PARTIALLY_DELIVERED])
            ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId))
            ->when($search !== '', fn ($q) => $q->where(fn ($sub) => $sub
                ->where('order_number', 'like', $term)
                ->orWhereHas('customer', fn ($customer) => $customer->where('name', 'like', $term))))
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'ulid', 'order_number', 'customer_id', 'branch_id', 'default_warehouse_id', 'status']);

        return response()->json([
            'data' => $orders->map(fn (SalesOrder $order): array => [
                'id' => $order->id,
                'ulid' => $order->ulid,
                'name' => $order->order_number,
                'order_number' => $order->order_number,
                'customer' => $order->customer->only(['id', 'name']),
                'branch_id' => $order->branch_id,
                'default_warehouse_id' => $order->default_warehouse_id,
                'status' => $order->status,
            ])->values()->all(),
        ]);
    }

    /**
     * Baris stockable SO dengan sisa kuantitas (quantity - delivered_quantity).
     */
    public function salesOrderItemOptions(SalesOrder $sales_order): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_order->branch_id, $this->resolveBranchScope(null));

        $items = $sales_order->items()
            ->with(['product:id,name', 'unit:id,name'])
            ->where('item_type', SalesOrderItem::ITEM_TYPE_STOCKABLE)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $items->map(fn (SalesOrderItem $item): array => [
                'id' => $item->id,
                'product' => $item->product?->only(['id', 'name']),
                'unit' => $item->unit?->only(['id', 'name']),
                'quantity' => $item->quantity,
                'delivered_quantity' => $item->delivered_quantity,
                'remaining_quantity' => number_format(
                    max((float) $item->quantity - (float) $item->delivered_quantity, 0),
                    2,
                    '.',
                    '',
                ),
            ])->values()->all(),
        ]);
    }

    public function dispatchOrder(Request $request, DeliveryOrder $delivery_order, DispatchDeliveryOrderAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($delivery_order->branch_id, $this->resolveBranchScope(null));

        $delivery = $action->execute($delivery_order, $request->user()?->id);

        return $this->present($delivery);
    }

    public function deliver(DeliveryOrder $delivery_order, DeliverAndCancelDeliveryOrderAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($delivery_order->branch_id, $this->resolveBranchScope(null));

        return $this->present($action->deliver($delivery_order));
    }

    public function cancel(DeliveryOrder $delivery_order, DeliverAndCancelDeliveryOrderAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($delivery_order->branch_id, $this->resolveBranchScope(null));

        $employee = auth()->user()?->employee;

        return $this->present($action->cancel(
            $delivery_order,
            canEdit: (bool) $employee?->hasPermission('delivery_order.edit'),
            canDispatch: (bool) $employee?->hasPermission('delivery_order.dispatch'),
        ));
    }

    /**
     * FK tugas picking memakai RESTRICT: tolak hapus DO bila ADA tugas picking yang merujuknya,
     * termasuk wave yang sudah completed/cancelled (baris task tetap memakai `delivery_order_id`).
     */
    private function guardNotInActivePickWave(DeliveryOrder $deliveryOrder): void
    {
        $inUse = WarehousePickTask::query()
            ->where('delivery_order_id', $deliveryOrder->id)
            ->exists()
            || WarehousePickTaskAllocation::query()
                ->where('delivery_order_id', $deliveryOrder->id)
                ->exists();

        if ($inUse) {
            throw ApiErrorException::translated(422, 'wms.pick_wave_in_use', 'wms_api.pick_wave_in_use');
        }
    }

    /**
     * Validasi payload setelah pengecekan cabang. `partial` memakai aturan `sometimes` untuk update.
     *
     * @return array<string, mixed>
     */
    private function validatedPayload(Request $request, bool $partial = false): array
    {
        $rules = (new SaveDeliveryOrderRequest)->rules();

        if ($partial) {
            // `sometimes` hanya untuk kunci top-level; kunci bertitik (items.*) tetap wajib bila array ada.
            $partialRules = [];
            foreach ($rules as $key => $rule) {
                $partialRules[$key] = str_contains((string) $key, '.')
                    ? $rule
                    : (is_array($rule) ? ['sometimes', ...$rule] : 'sometimes|' . $rule);
            }
            $rules = $partialRules;
        }

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return $validator->validated();
    }

    private function present(DeliveryOrder $delivery, int $status = 200): JsonResponse
    {
        $delivery->load(['salesOrder', 'customer', 'branch', 'warehouse', 'company', 'journalEntry', 'items.product', 'items.unit']);

        return (new DeliveryOrderResource($delivery))->response()->setStatusCode($status);
    }
}

<?php

namespace App\Http\Controllers;

use App\Actions\SalesReturns\CancelSalesReturnAction;
use App\Actions\SalesReturns\ConfirmSalesReturnAction;
use App\Actions\SalesReturns\SalesReturnQuantityGuard;
use App\Actions\SalesReturns\SaveSalesReturnDraftAction;
use App\Http\Controllers\Concerns\DeletesOnlyDraftDocuments;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\SalesReturns\SaveSalesReturnRequest;
use App\Http\Resources\SalesReturnResource;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\SalesReturn;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Retur penjualan O2C (T1B-PR8). URL publik memakai `ulid` (Rule 10).
 *
 * Otorisasi cabang (seragam, sama dengan surat jalan):
 * - Record atau cabang di luar cabang user -> 404 SEBELUM validasi payload (tanpa oracle 422/403).
 * - Filter `branch_id` pada index dipaksa ke cabang user untuk user ber-cakupan cabang.
 */
class SalesReturnController extends Controller
{
    use DeletesOnlyDraftDocuments;
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchScope($request->integer('branch_id') ?: null);

        $search = is_string($request->input('search')) ? trim((string) $request->input('search')) : '';
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $companyId = $this->activeCompanyId($request);

        $returns = SalesReturn::query()
            ->with(SalesReturn::RESOURCE_RELATIONS)
            ->tap(fn ($q) => CompanyQueryScope::apply($q, $companyId))
            ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId))
            ->when(is_string($request->input('status')) && $request->input('status') !== '', fn ($q) => $q->where('status', (string) $request->input('status')))
            ->when($search !== '', fn ($q) => $q->where(fn ($sub) => $sub
                ->where('return_number', 'like', $term)
                ->orWhere('reason', 'like', $term)
                ->orWhereHas('customer', fn ($customer) => $customer->where('name', 'like', $term))))
            ->orderByDesc('return_date')
            ->orderByDesc('id')
            ->paginate($perPage);

        return SalesReturnResource::collection($returns)->response();
    }

    public function store(Request $request, DeliveryOrder $delivery_order, SaveSalesReturnDraftAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($delivery_order->branch_id, $this->resolveBranchScope(null));

        return $this->persistNewReturn($request, $delivery_order, $action);
    }

    public function show(SalesReturn $sales_return): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_return->branch_id, $this->resolveBranchScope(null));

        return $this->present($sales_return);
    }

    public function update(Request $request, SalesReturn $sales_return, SaveSalesReturnDraftAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_return->branch_id, $this->resolveBranchScope(null));

        $validated = $this->validatedPayload($request, partial: true);
        $items = $validated['items'] ?? null;
        unset($validated['items']);

        return $this->present($action->update($sales_return, $validated, $items));
    }

    public function destroy(SalesReturn $sales_return): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_return->branch_id, $this->resolveBranchScope(null));

        return $this->destroyDraftDocument($sales_return);
    }

    /**
     * `POST /api/sales-returns` dengan `delivery_order_id` di body. Surat jalan di-resolve dan cabangnya
     * diperiksa SEBELUM validasi payload, agar DO milik cabang lain selalu 404 (tanpa oracle 422).
     */
    public function storeFromBody(Request $request, SaveSalesReturnDraftAction $action): JsonResponse
    {
        $deliveryOrderKey = $request->input('delivery_order_id');

        // Hanya skalar yang diterima (anti array injection). ULID (26 karakter) atau id numerik.
        if (! is_string($deliveryOrderKey) && ! is_int($deliveryOrderKey)) {
            abort(404);
        }

        $key = (string) $deliveryOrderKey;
        $byId = ctype_digit($key) && strlen($key) < 20;
        $deliveryOrder = DeliveryOrder::query()
            ->when(
                $byId,
                fn ($q) => $q->whereKey((int) $key),
                fn ($q) => $q->where('ulid', $key),
            )
            ->first();

        if ($deliveryOrder === null) {
            abort(404);
        }

        $this->abortUnlessCompanyInScope($request, $deliveryOrder->company_id !== null ? (int) $deliveryOrder->company_id : $this->companyScopeResolver()->defaultCompanyId());
        $this->ensureRecordInAllowedBranch($deliveryOrder->branch_id, $this->resolveBranchScope(null));

        return $this->persistNewReturn($request, $deliveryOrder, $action);
    }

    public function confirm(SalesReturn $sales_return, ConfirmSalesReturnAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_return->branch_id, $this->resolveBranchScope(null));

        return $this->present($action->execute($sales_return, auth()->id()));
    }

    /**
     * Status-gated (sama dengan DeliveryOrderController::cancel): batal `draft` butuh `sales_return.edit`,
     * batal `confirmed` WAJIB `sales_return.confirm` (pemisahan tugas). Status lain ditolak action (422).
     */
    public function cancel(SalesReturn $sales_return, CancelSalesReturnAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_return->branch_id, $this->resolveBranchScope(null));

        $employee = auth()->user()?->employee;

        return $this->present($action->execute(
            $sales_return,
            auth()->id(),
            canEdit: (bool) $employee?->hasPermission('sales_return.edit'),
            canConfirm: (bool) $employee?->hasPermission('sales_return.confirm'),
        ));
    }

    /**
     * Surat jalan yang bisa diretur (dispatched/delivered) pada cabang yang diizinkan. Baca-saja.
     */
    public function deliveryOrderOptions(Request $request): JsonResponse
    {
        $scopedBranchId = $this->resolveBranchScope($request->integer('branch_id') ?: null);
        $companyId = $this->activeCompanyId($request);

        $search = is_string($request->input('search')) ? trim((string) $request->input('search')) : '';
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $deliveries = DeliveryOrder::query()
            ->with('customer:id,name')
            ->tap(fn ($q) => CompanyQueryScope::apply($q, $companyId))
            ->whereIn('status', [DeliveryOrder::STATUS_DISPATCHED, DeliveryOrder::STATUS_DELIVERED])
            ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId))
            ->when($search !== '', fn ($q) => $q->where(fn ($sub) => $sub
                ->where('delivery_number', 'like', $term)
                ->orWhereHas('customer', fn ($customer) => $customer->where('name', 'like', $term))))
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'ulid', 'delivery_number', 'customer_id', 'branch_id', 'warehouse_id', 'status']);

        return response()->json([
            'data' => $deliveries->map(fn (DeliveryOrder $delivery): array => [
                'id' => $delivery->id,
                'ulid' => $delivery->ulid,
                'name' => $delivery->delivery_number,
                'delivery_number' => $delivery->delivery_number,
                'customer' => $delivery->customer?->only(['id', 'name']),
                'branch_id' => $delivery->branch_id,
                'warehouse_id' => $delivery->warehouse_id,
                'status' => $delivery->status,
            ])->values()->all(),
        ]);
    }

    /**
     * Baris surat jalan dengan sisa yang masih bisa diretur (terkirim - retur confirmed/draft lain).
     * Angka sisa ini informasi UI; batas final tetap dijaga SaveSalesReturnDraftAction (anti over-return).
     */
    public function deliveryOrderItemOptions(DeliveryOrder $delivery_order): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($delivery_order->branch_id, $this->resolveBranchScope(null));

        $items = DeliveryOrderItem::query()
            ->with(['product:id,name', 'unit:id,name', 'salesOrderItem:id,unit_price'])
            ->where('delivery_order_id', $delivery_order->id)
            ->orderBy('id')
            ->get();

        // Satu agregat untuk seluruh baris DO (bukan query per baris). Kebijakan sama dengan
        // SalesReturnQuantityGuard: sisa = terkirim - (draft + confirmed).
        $returnedByItem = DB::table('sales_return_items')
            ->join('sales_returns', 'sales_returns.id', '=', 'sales_return_items.sales_return_id')
            ->whereIn('sales_return_items.delivery_order_item_id', $items->pluck('id'))
            ->whereIn('sales_returns.status', SalesReturnQuantityGuard::CONSUMING_STATUSES)
            ->groupBy('sales_return_items.delivery_order_item_id')
            ->select('sales_return_items.delivery_order_item_id', DB::raw('SUM(sales_return_items.quantity) AS returned'))
            ->pluck('returned', 'delivery_order_item_id');

        return response()->json([
            'data' => $items->map(function (DeliveryOrderItem $item) use ($returnedByItem): array {
                $returned = (float) ($returnedByItem[$item->id] ?? 0);

                return [
                    'id' => $item->id,
                    'sales_order_item_id' => $item->sales_order_item_id,
                    'product' => $item->product?->only(['id', 'name']),
                    'unit' => $item->unit?->only(['id', 'name']),
                    'quantity_delivered' => $item->quantity_delivered,
                    'returnable_quantity' => number_format(max((float) $item->quantity_delivered - $returned, 0), 2, '.', ''),
                    'unit_cost' => $item->unit_cost,
                    'unit_price' => (string) $item->salesOrderItem->unit_price,
                ];
            })->values()->all(),
        ]);
    }

    private function persistNewReturn(Request $request, DeliveryOrder $deliveryOrder, SaveSalesReturnDraftAction $action): JsonResponse
    {
        $validated = $this->validatedPayload($request);
        $items = $validated['items'];
        unset($validated['items']);

        return $this->present($action->create($deliveryOrder, $validated, $items, $request->user()?->id), 201);
    }

    /**
     * Validasi payload setelah pengecekan cabang. Dipanggil controller, bukan otomatis oleh Laravel,
     * agar cek cabang selalu berjalan lebih dulu.
     *
     * @return array<string, mixed>
     */
    private function validatedPayload(Request $request, bool $partial = false): array
    {
        $formRequest = new SaveSalesReturnRequest;
        $rules = $partial ? $formRequest->partialRules() : $formRequest->rules();

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return $validator->validated();
    }

    private function present(SalesReturn $return, int $status = 200): JsonResponse
    {
        $return->load(SalesReturn::RESOURCE_RELATIONS);

        return (new SalesReturnResource($return))->response()->setStatusCode($status);
    }
}

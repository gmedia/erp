<?php

namespace App\Http\Controllers;

use App\Actions\DocumentPdf\ExportBusinessDocumentPdfAction;
use App\Actions\SalesOrders\BillSalesOrderMilestoneAction;
use App\Actions\SalesOrders\ConfirmSalesOrderAction;
use App\Actions\SalesOrders\GenerateInvoiceFromSalesOrderAction;
use App\Actions\SalesOrders\StoreSalesOrderAction;
use App\Http\Controllers\Concerns\DeletesOnlyDraftDocuments;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\RespondsWithDocumentPdf;
use App\Http\Requests\SalesOrders\StoreSalesOrderRequest;
use App\Http\Requests\SalesOrders\UpdateSalesOrderRequest;
use App\Http\Resources\SalesOrderResource;
use App\Models\DeliveryOrder;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderBillingMilestone;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Support\Company\CompanyQueryScope;
use App\Support\Database\TransactionRetrier;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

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
    use ResolvesCompanyScope;
    use RespondsWithDocumentPdf;

    /** Kolom NOT NULL: tidak boleh dikosongkan lewat PUT (nilai null dibuang, bukan ditimpa). */
    private const NON_NULLABLE_COLUMNS = [
        'order_number',
        'company_id',
        'billing_mode',
        'currency',
        'customer_id',
        'branch_id',
        'order_date',
    ];

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max($this->queryInt($request, 'per_page') ?? 15, 1), 100);
        $scopedBranchId = $this->resolveBranchScope($this->queryInt($request, 'branch_id'));
        $customerId = $this->queryInt($request, 'customer_id');

        $status = $request->query('status');
        $search = $request->query('search');

        $companyId = $this->activeCompanyId($request);

        $orders = SalesOrder::query()
            ->with(SalesOrderResource::RELATIONS)
            ->tap(fn ($q) => CompanyQueryScope::apply($q, $companyId))
            ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId))
            ->when(is_string($status) && $status !== '', fn ($q) => $q->where('status', $status))
            ->when($customerId !== null, fn ($q) => $q->where('customer_id', $customerId))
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
        $this->stampActiveCompany($request, $validated);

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

    /**
     * Ubah SO draft secara atomik: header dan baris/termin diperbarui dalam SATU transaksi dengan
     * kunci baris, lalu status dicek ulang di dalam transaksi (cegah race dengan konfirmasi).
     *
     * Partial PUT aman: kolom NOT NULL yang tidak dikirim tidak ditimpa; kolom nullable boleh dikosongkan.
     */
    public function update(UpdateSalesOrderRequest $request, SalesOrder $sales_order, StoreSalesOrderAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_order->branch_id, $this->resolveBranchScope(null));

        $validated = $request->validated();
        $items = $validated['items'] ?? null;
        $milestones = $validated['milestones'] ?? [];
        unset($validated['items'], $validated['milestones']);

        if (! empty($validated['company_id'])) {
            $this->abortUnlessCompanyInScope($request, (int) $validated['company_id']);
        }

        if (array_key_exists('branch_id', $validated)) {
            $this->ensureTargetBranchAllowed((int) $validated['branch_id'], $this->resolveBranchScope(null));
            $validated['branch_id'] = (int) $validated['branch_id'];
        }

        // Hanya kolom NOT NULL yang di-strip bila null; kolom nullable (notes, payment_terms, dst.) boleh dikosongkan.
        $validated = array_filter(
            $validated,
            static fn ($value, $key) => $value !== null || ! in_array($key, self::NON_NULLABLE_COLUMNS, true),
            ARRAY_FILTER_USE_BOTH,
        );

        $requestedBillingMode = $validated['billing_mode'] ?? null;
        $milestonesSent = $request->has('milestones');

        TransactionRetrier::run(function () use ($sales_order, $validated, $items, $milestones, $milestonesSent, $requestedBillingMode, $action): void {
            /** @var SalesOrder $locked */
            $locked = SalesOrder::query()->whereKey($sales_order->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== SalesOrder::STATUS_DRAFT) {
                throw ValidationException::withMessages([
                    'status' => [__('sales_orders.only_draft_editable')],
                ]);
            }

            $previousBillingMode = (string) $locked->billing_mode;
            $billingModeChanged = $requestedBillingMode !== null && $requestedBillingMode !== $previousBillingMode;

            $locked->update($validated);

            if (is_array($items)) {
                $action->replaceDraftLines($locked, $items, $milestones);

                return;
            }

            if ($milestonesSent || $billingModeChanged) {
                $action->replaceDraftMilestones(
                    $locked->refresh(),
                    (string) $locked->billing_mode,
                    $milestones,
                );
            }
        }, 'concurrency.conflict');

        return $this->present($sales_order->refresh());
    }

    public function destroy(SalesOrder $sales_order): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_order->branch_id, $this->resolveBranchScope(null));

        return $this->destroyDraftDocument($sales_order);
    }

    public function pdf(Request $request, SalesOrder $sales_order, ExportBusinessDocumentPdfAction $action): Response
    {
        $this->ensureRecordInAllowedBranch($sales_order->branch_id, $this->resolveBranchScope(null));

        return $this->documentPdfResponse($request, $action, $sales_order, $sales_order->order_number);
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
    /**
     * Penagihan SO. `delivery_order_id` opsional (ULID surat jalan asal). Surat jalan di luar cabang
     * user, atau milik SO lain, dijawab 404 seragam (tidak membocorkan keberadaannya).
     */
    public function createInvoice(Request $request, SalesOrder $sales_order, GenerateInvoiceFromSalesOrderAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_order->branch_id, $this->resolveBranchScope(null));

        $deliveryOrder = $this->resolveOptionalDeliveryOrder($request, $sales_order);

        $invoice = $action->execute($sales_order, $request->user()?->id, $deliveryOrder);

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

    /**
     * Pelanggan, penawaran, dan gudang diperiksa StoreSalesOrderRequest.
     */
    protected function payloadReferences(): array
    {
        return [
            'items.*.product_id' => Product::class,
            'items.*.tax_group_id' => TaxGroup::class,
            'items.*.tax_rule_id' => TaxRule::class,
        ];
    }

    /**
     * Query integer yang aman: hanya skalar numerik yang diterima. Array (`?customer_id[]=999`) atau
     * teks non-numerik menghasilkan null, bukan hasil cast yang menyesatkan.
     */
    private function queryInt(Request $request, string $key): ?int
    {
        $value = $request->query($key);

        if (! is_scalar($value) || ! is_numeric($value)) {
            return null;
        }

        $int = (int) $value;

        return $int > 0 ? $int : null;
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

    /**
     * Surat jalan opsional dari body (`delivery_order_id`, ULID). Null bila tidak dikirim.
     * Cabang DO di luar cabang user atau bukan milik SO ini -> 404 (seragam dengan record lain).
     */
    private function resolveOptionalDeliveryOrder(Request $request, SalesOrder $salesOrder): ?DeliveryOrder
    {
        $ulid = $request->input('delivery_order_id');

        if (! is_string($ulid) || $ulid === '') {
            return null;
        }

        $deliveryOrder = DeliveryOrder::query()->where('ulid', $ulid)->first();

        if ($deliveryOrder === null || $deliveryOrder->sales_order_id !== $salesOrder->id) {
            abort(404);
        }

        $this->abortUnlessCompanyInScope($request, $deliveryOrder->company_id !== null ? (int) $deliveryOrder->company_id : $this->companyScopeResolver()->defaultCompanyId());

        $this->ensureRecordInAllowedBranch($deliveryOrder->branch_id, $this->resolveBranchScope(null));

        return $deliveryOrder;
    }
}

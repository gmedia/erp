<?php

namespace App\Http\Controllers;

use App\Actions\AccountingPosting\PostSupplierBillJournalAction;
use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Actions\SupplierBills\ExportSupplierBillsAction;
use App\Actions\SupplierBills\IndexSupplierBillsAction;
use App\Actions\SupplierBills\SyncSupplierBillItemsAction;
use App\Actions\ThreeWayMatch\ApproveSupplierBillMatchVarianceAction;
use App\DTOs\SupplierBills\UpdateSupplierBillData;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\CancelsPostedDocuments;
use App\Http\Controllers\Concerns\DeletesOnlyDraftDocuments;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\LoadsResourceRelations;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\StoresItemsInTransaction;
use App\Http\Requests\SupplierBills\ExportSupplierBillRequest;
use App\Http\Requests\SupplierBills\IndexSupplierBillRequest;
use App\Http\Requests\SupplierBills\StoreSupplierBillRequest;
use App\Http\Requests\SupplierBills\UpdateSupplierBillRequest;
use App\Http\Resources\SupplierBills\SupplierBillCollection;
use App\Http\Resources\SupplierBills\SupplierBillResource;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierBillMatchException;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Models\ThreeWayMatchPolicy;
use App\Models\User;
use App\Services\ThreeWayMatch\ThreeWayMatchEvaluator;
use App\Support\Database\TransactionRetrier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SupplierBillController extends Controller
{
    use CancelsPostedDocuments;
    use DeletesOnlyDraftDocuments;
    use EnforcesBranchRecordScope;
    use LoadsResourceRelations;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;
    use StoresItemsInTransaction;

    public function index(IndexSupplierBillRequest $request, IndexSupplierBillsAction $action): JsonResponse
    {
        $this->applyBranchScopeToQuery($request);

        $supplierBills = $action->execute($request, $this->activeCompanyId($request));

        return (new SupplierBillCollection($supplierBills))->response();
    }

    public function store(
        StoreSupplierBillRequest $request,
        SyncSupplierBillItemsAction $syncItems,
        PostSupplierBillJournalAction $postJournal,
        ThreeWayMatchEvaluator $evaluator
    ): JsonResponse {
        $validated = $request->validated();
        $this->stampActiveCompany($request, $validated);
        $this->enforceBranchOnStore($validated);
        $items = $validated['items'];
        unset($validated['items']);

        $validated['created_by'] = Auth::id();

        $isConfirmedOnCreate = ($validated['status'] ?? null) === 'confirmed';

        $supplierBill = $this->storeWithSyncedItems(
            attributes: $validated,
            items: $items,
            creator: static fn (array $attributes): SupplierBill => SupplierBill::create($attributes),
            assignDocumentNumber: function (SupplierBill $supplierBill): void {
                $this->assignSequentialDocumentNumber($supplierBill, 'bill_number', 'BILL');
            },
            syncItems: function (SupplierBill $supplierBill, array $items) use ($syncItems): void {
                $syncItems->execute($supplierBill, $items);
            },
            afterCommit: $isConfirmedOnCreate
                ? function (SupplierBill $supplierBill) use ($postJournal, $evaluator): void {
                    $supplierBill->refresh();

                    if (! $this->evaluateThreeWayMatchGate($supplierBill, $evaluator)) {
                        return;
                    }

                    $supplierBill->update([
                        'confirmed_by' => Auth::id(),
                        'confirmed_at' => now()->toIso8601String(),
                    ]);
                    $postJournal->execute($supplierBill->refresh());
                }
            : null,
        );

        return (new SupplierBillResource($this->loadResourceRelations($supplierBill)))->response()->setStatusCode(201);
    }

    public function show(SupplierBill $supplierBill): JsonResponse
    {
        $this->abortUnlessBranchInScope($supplierBill->branch_id);

        return (new SupplierBillResource($this->loadResourceRelations($supplierBill)))->response();
    }

    public function update(
        UpdateSupplierBillRequest $request,
        SupplierBill $supplierBill,
        SyncSupplierBillItemsAction $syncItems,
        PostSupplierBillJournalAction $postJournal,
        ReverseDocumentJournalAction $reverseJournal,
        ThreeWayMatchEvaluator $evaluator,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($supplierBill->branch_id);

        $validated = $request->validated();
        $this->stripBranchIfScoped($validated);
        $items = $validated['items'] ?? null;
        unset($validated['items']);

        if (
            $supplierBill->status === 'pending_match_approval'
            && $request->hasAny([
                'items',
                'grand_total',
                'subtotal',
                'tax_amount',
                'discount_amount',
                'supplier_id',
                'purchase_order_id',
                'currency',
                'exchange_rate',
            ])
        ) {
            throw ValidationException::withMessages([
                'status' => [__('posted_document.values_locked')],
            ]);
        }

        // Issue #375 (review #426 butir 5 & 6): bill yang sudah membawa pembayaran (partially_paid,
        // paid, overdue) dibatalkan lewat jalur ini walau jurnalnya kosong (data lama), supaya alokasi
        // dilepas. Draft dan confirmed tanpa jurnal tetap lewat update biasa.
        $isPostedCancel = ($validated['status'] ?? null) === 'cancelled'
            && (
                $supplierBill->journal_entry_id !== null
                || in_array($supplierBill->status, ['partially_paid', 'paid', 'overdue'], true)
            );

        if ($isPostedCancel) {
            $this->cancelPostedDocument(
                document: $supplierBill,
                attributes: array_merge($validated, ['status' => 'cancelled']),
                blockers: [
                    [
                        static fn (SupplierBill $bill): bool => $bill->paymentAllocations()
                            ->whereHas('payment', fn ($q) => $q->whereIn('status', ['confirmed', 'reconciled']))
                            ->exists(),
                        __('Supplier bill still has active payment allocations. Remove them before cancelling.'),
                    ],
                    // Nota retur sudah membalik sebagian PPN masukan tagihan ini (#2252).
                    [
                        static fn (SupplierBill $bill): bool => TaxInvoice::query()->activePurchaseNotaReturOf($bill)->exists(),
                        __('purchase_nota_retur.bill_has_active_note'),
                    ],
                ],
                reference: $supplierBill->bill_number,
                label: 'Bill',
                reverseJournal: $reverseJournal,
            );

            return (new SupplierBillResource($this->loadResourceRelations($supplierBill)))->response();
        }

        $isNewlyConfirmed = ($validated['status'] ?? null) === 'confirmed' && $supplierBill->confirmed_at === null;

        // B4: dihitung sebelum update() karena setelahnya mata uang tersimpan sudah berubah.
        $currencyChanged = $syncItems->currencyChangesWithoutRate($supplierBill, $validated);

        // Blocker #2b: header, FX, dan jurnal dalam SATU transaksi (atomik terhadap 422 fx.rate_not_found).
        TransactionRetrier::run(function () use ($supplierBill, $validated, $items, $syncItems, $postJournal, $isNewlyConfirmed, $currencyChanged, $evaluator): void {
            $this->updateWithSyncedItems(
                model: $supplierBill,
                attributes: $validated,
                items: $items,
                payloadResolver: static function (array $attributes): array {
                    return UpdateSupplierBillData::fromArray($attributes)->toArray();
                },
                syncItems: function (SupplierBill $supplierBill, array $items) use ($syncItems, $validated, $currencyChanged): void {
                    $syncItems->resetRateBeforeSync($supplierBill, $validated, $currencyChanged);
                    $syncItems->execute($supplierBill, $items);
                },
                afterCommit: null,
            );

            // B4 + Blocker #2a: PUT tanpa items (termasuk saat status ikut confirmed) -> ulang kurs & base_*.
            if ($items === null) {
                $syncItems->refreshHeaderFx($supplierBill->refresh(), $validated, $currencyChanged);
            }

            if ($isNewlyConfirmed) {
                $current = $supplierBill->refresh();

                if (! $this->evaluateThreeWayMatchGate($current, $evaluator)) {
                    return;
                }

                $current->update([
                    'confirmed_by' => Auth::id(),
                    'confirmed_at' => now()->toIso8601String(),
                    'amount_due' => $this->outstandingAmountDue($current),
                ]);
                $postJournal->execute($current->refresh());
            }
        });

        return (new SupplierBillResource($this->loadResourceRelations($supplierBill->refresh())))->response();
    }

    public function destroy(SupplierBill $supplierBill): JsonResponse
    {
        $this->abortUnlessBranchInScope($supplierBill->branch_id);

        return $this->destroyDraftDocument($supplierBill, function () use ($supplierBill): void {
            TransactionRetrier::run(function () use ($supplierBill): void {
                $locked = SupplierBill::query()->whereKey($supplierBill->getKey())->lockForUpdate()->firstOrFail();

                if ($locked->status !== 'draft') {
                    throw ValidationException::withMessages([
                        'status' => [__('Only draft documents can be deleted. Cancel the document instead.')],
                    ]);
                }

                // Relasi morph tanpa foreign key: rincian pajak tidak ikut terhapus sendiri (#2312).
                $locked->taxDocumentLines()->delete();
                $locked->delete();
            });
        });
    }

    public function export(ExportSupplierBillRequest $request, ExportSupplierBillsAction $action): JsonResponse
    {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }

    public function showThreeWayMatchPolicy(Request $request): JsonResponse
    {
        $policy = ThreeWayMatchPolicy::query()
            ->where('company_id', $this->activeCompanyId($request))
            ->first();

        return response()->json(['data' => $this->threeWayMatchPolicyPayload($policy)]);
    }

    public function updateThreeWayMatchPolicy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'qty_tolerance_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'price_tolerance_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'amount_tolerance_base' => ['sometimes', 'numeric', 'min:0'],
            'action_on_variance' => [
                'sometimes',
                'string',
                Rule::in([ThreeWayMatchPolicy::ACTION_HOLD_FOR_APPROVAL, 'hard_block']),
            ],
            'require_gr_for_stockable_items' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $policy = ThreeWayMatchPolicy::query()->updateOrCreate(
            ['company_id' => $this->activeCompanyId($request)],
            $validated,
        );

        return response()->json(['data' => $this->threeWayMatchPolicyPayload($policy)]);
    }

    public function matchExceptions(SupplierBill $supplierBill): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($supplierBill->branch_id, $this->resolveBranchScope(null));

        $rows = $supplierBill->matchExceptions()
            ->orderBy('id')
            ->get()
            ->map(static function (SupplierBillMatchException $exception): array {
                return [
                    'id' => $exception->id,
                    'ulid' => $exception->ulid,
                    'supplier_bill_id' => $exception->supplier_bill_id,
                    'supplier_bill_item_id' => $exception->supplier_bill_item_id,
                    'purchase_order_item_id' => $exception->purchase_order_item_id,
                    'goods_receipt_item_id' => $exception->goods_receipt_item_id,
                    'exception_code' => $exception->exception_code,
                    'ordered_qty' => $exception->ordered_qty !== null ? (string) $exception->ordered_qty : null,
                    'net_received_qty' => $exception->net_received_qty !== null ? (string) $exception->net_received_qty : null,
                    'cumulative_billed_qty' => $exception->cumulative_billed_qty !== null
                        ? (string) $exception->cumulative_billed_qty
                        : null,
                    'po_unit_price' => $exception->po_unit_price !== null ? (string) $exception->po_unit_price : null,
                    'bill_net_unit_price' => $exception->bill_net_unit_price !== null
                        ? (string) $exception->bill_net_unit_price
                        : null,
                    'commercial_price_variance_base' => (string) $exception->commercial_price_variance_base,
                    'fx_rate_delta_base' => (string) $exception->fx_rate_delta_base,
                    'book_code' => $exception->book_code,
                    'status' => $exception->status,
                    'override_reason' => $exception->override_reason,
                    'approved_by' => $exception->approved_by,
                    'approved_at' => $exception->approved_at?->toIso8601String(),
                    'created_at' => $exception->created_at?->toIso8601String(),
                    'updated_at' => $exception->updated_at?->toIso8601String(),
                ];
            })
            ->all();

        return response()->json(['data' => $rows]);
    }

    public function approveMatchVariance(
        Request $request,
        SupplierBill $supplierBill,
        ApproveSupplierBillMatchVarianceAction $action,
    ): JsonResponse {
        $this->ensureRecordInAllowedBranch($supplierBill->branch_id, $this->resolveBranchScope(null));

        $validated = $request->validate([
            'override_reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        /** @var User $approver */
        $approver = $request->user();
        $bill = $action->execute($supplierBill, (string) $validated['override_reason'], $approver);

        return (new SupplierBillResource($this->loadResourceRelations($bill)))->response();
    }

    protected function resourceRelations(): array
    {
        return [
            'supplier',
            'branch',
            'department',
            'fiscalYear',
            'purchaseOrder',
            'goodsReceipt',
            'creator',
            'confirmer',
            'items.product',
            'items.account',
            'items.taxRule',
        ];
    }

    protected function payloadReferences(): array
    {
        return [
            'supplier_id' => Supplier::class,
            'purchase_order_id' => PurchaseOrder::class,
            'goods_receipt_id' => GoodsReceipt::class,
            'items.*.goods_receipt_item_id' => GoodsReceiptItem::class,
            'items.*.product_id' => Product::class,
            'items.*.tax_rule_id' => TaxRule::class,
        ];
    }

    private function evaluateThreeWayMatchGate(SupplierBill $bill, ThreeWayMatchEvaluator $evaluator): bool
    {
        $result = $evaluator->evaluateAndAllocate($bill, lockRows: true);
        $hasException = false;

        foreach ($result['items'] as $line) {
            if (str_starts_with((string) ($line['match_status'] ?? ''), 'exception_')) {
                $hasException = true;
                break;
            }
        }

        if (! $hasException) {
            return true;
        }

        if ($this->resolveMatchActionOnVariance($bill) === 'hard_block') {
            throw ApiErrorException::translated(
                422,
                'three_way_match.variance_blocked',
                'three_way_match.variance_blocked',
            );
        }

        $bill->update([
            'status' => 'pending_match_approval',
            'confirmed_by' => null,
            'confirmed_at' => null,
        ]);
        $bill->refresh();

        DB::afterCommit(fn () => Event::dispatch('erp.domain_event', [
            'supplier_bill.match_exception',
            $bill->company_id,
            $bill->branch_id,
            [
                'ulid' => $bill->ulid,
                'bill_number' => $bill->bill_number,
                'supplier_id' => $bill->supplier_id,
                'grand_total' => (string) $bill->grand_total,
                'currency' => $bill->currency,
                'status' => $bill->status,
                'branch_id' => $bill->branch_id,
            ],
            'supplier_bill.match_exception:' . $bill->ulid,
        ]));

        return false;
    }

    private function resolveMatchActionOnVariance(SupplierBill $bill): string
    {
        $companyId = $bill->company_id !== null ? (int) $bill->company_id : SupplierBill::resolveCompanyIdFor($bill);

        if ($companyId === null) {
            return ThreeWayMatchPolicy::ACTION_HOLD_FOR_APPROVAL;
        }

        $action = ThreeWayMatchPolicy::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->value('action_on_variance');

        return is_string($action) && $action !== '' ? $action : ThreeWayMatchPolicy::ACTION_HOLD_FOR_APPROVAL;
    }

    private function outstandingAmountDue(SupplierBill $bill): string
    {
        $paid = bcadd(
            (string) ($bill->amount_paid ?? '0'),
            (string) ($bill->withholding_tax_amount ?? '0'),
            2,
        );
        $due = bcsub((string) $bill->grand_total, $paid, 2);

        return bccomp($due, '0', 2) < 0 ? '0.00' : $due;
    }

    /**
     * @return array<string, mixed>
     */
    private function threeWayMatchPolicyPayload(?ThreeWayMatchPolicy $policy): array
    {
        return [
            'id' => $policy?->id,
            'ulid' => $policy?->ulid,
            'company_id' => $policy?->company_id,
            'qty_tolerance_percent' => $policy !== null ? (string) $policy->qty_tolerance_percent : '0.0000',
            'price_tolerance_percent' => $policy !== null ? (string) $policy->price_tolerance_percent : '1.0000',
            'amount_tolerance_base' => $policy !== null ? (string) $policy->amount_tolerance_base : '10000.0000',
            'action_on_variance' => $policy !== null
                ? $policy->action_on_variance
                : ThreeWayMatchPolicy::ACTION_HOLD_FOR_APPROVAL,
            'require_gr_for_stockable_items' => $policy !== null ? (bool) $policy->require_gr_for_stockable_items : true,
            'is_active' => $policy !== null ? (bool) $policy->is_active : true,
        ];
    }
}

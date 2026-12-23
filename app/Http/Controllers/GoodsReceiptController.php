<?php

namespace App\Http\Controllers;

use App\Actions\AccountingPosting\PostGoodsReceiptJournalAction;
use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Actions\GoodsReceipts\EnsurePurchaseOrderAllowsConfirmedReceiptAction;
use App\Actions\GoodsReceipts\EnsurePurchaseOrderLineNotOverReceivedAction;
use App\Actions\GoodsReceipts\EnsureStoredItemsAcceptedWithinReceivedAction;
use App\Actions\GoodsReceipts\ExportGoodsReceiptsAction;
use App\Actions\GoodsReceipts\IndexGoodsReceiptsAction;
use App\Actions\GoodsReceipts\ListGoodsReceiptItemOptionsAction;
use App\Actions\GoodsReceipts\PostGoodsReceiptMovementsAction;
use App\Actions\GoodsReceipts\SyncGoodsReceiptItemsAction;
use App\DTOs\GoodsReceipts\UpdateGoodsReceiptData;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\CancelsPostedDocuments;
use App\Http\Controllers\Concerns\DeletesOnlyDraftDocuments;
use App\Http\Controllers\Concerns\LoadsResourceRelations;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\StoresItemsInTransaction;
use App\Http\Requests\GoodsReceipts\ExportGoodsReceiptRequest;
use App\Http\Requests\GoodsReceipts\IndexGoodsReceiptRequest;
use App\Http\Requests\GoodsReceipts\StoreGoodsReceiptRequest;
use App\Http\Requests\GoodsReceipts\UpdateGoodsReceiptRequest;
use App\Http\Resources\GoodsReceipts\GoodsReceiptCollection;
use App\Http\Resources\GoodsReceipts\GoodsReceiptResource;
use App\Models\Employee;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnItem;
use App\Services\PurchaseOrderReceiptService;
use App\Services\StockPostingService;
use App\Support\Concurrency\StaleRecordGuard;
use App\Support\Database\TransactionRetrier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class GoodsReceiptController extends Controller
{
    use CancelsPostedDocuments;
    use DeletesOnlyDraftDocuments;
    use LoadsResourceRelations;
    use ResolvesCompanyScope;
    use StoresItemsInTransaction;

    public function index(IndexGoodsReceiptRequest $request, IndexGoodsReceiptsAction $action): JsonResponse
    {
        $goodsReceipts = $action->execute($request, $this->activeCompanyId($request));

        return (new GoodsReceiptCollection($goodsReceipts))->response();
    }

    public function store(
        StoreGoodsReceiptRequest $request,
        SyncGoodsReceiptItemsAction $syncItems,
        PostGoodsReceiptJournalAction $postJournal,
        PostGoodsReceiptMovementsAction $postMovements,
        EnsurePurchaseOrderAllowsConfirmedReceiptAction $guardPurchaseOrder,
        EnsurePurchaseOrderLineNotOverReceivedAction $guardPurchaseOrderLines,
    ): JsonResponse {
        $validated = $request->validated();
        $this->stampActiveCompany($request, $validated);
        $items = $validated['items'];
        unset($validated['items']);

        $validated['created_by'] = Auth::id();

        $isConfirmedOnCreate = ($validated['status'] ?? null) === 'confirmed';

        if ($isConfirmedOnCreate) {
            $validated['confirmed_by'] = Auth::id();
            $validated['confirmed_at'] = now()->toIso8601String();
        }

        // Issue #367: GR yang dibuat langsung confirmed harus membentuk stok dan jurnal
        // dalam transaksi yang sama. Kegagalan posting ikut membatalkan dokumen.
        $goodsReceipt = TransactionRetrier::run(function () use (
            $validated,
            $items,
            $isConfirmedOnCreate,
            $guardPurchaseOrder,
            $guardPurchaseOrderLines,
            $syncItems,
            $postJournal,
            $postMovements,
        ): GoodsReceipt {
            if ($isConfirmedOnCreate) {
                $guardPurchaseOrder->execute((int) $validated['purchase_order_id']);
                $guardPurchaseOrderLines->execute((int) $validated['purchase_order_id'], $items);
            }

            return $this->storeWithSyncedItems(
                attributes: $validated,
                items: $items,
                creator: static fn (array $attributes): GoodsReceipt => GoodsReceipt::create($attributes),
                assignDocumentNumber: function (GoodsReceipt $goodsReceipt): void {
                    $this->assignSequentialDocumentNumber($goodsReceipt, 'gr_number', 'GR');
                },
                syncItems: function (GoodsReceipt $goodsReceipt, array $items) use ($syncItems): void {
                    $syncItems->execute($goodsReceipt, $items);
                },
                afterCommit: $isConfirmedOnCreate
                    ? function (GoodsReceipt $goodsReceipt) use ($postJournal, $postMovements): void {
                        $postJournal->execute($goodsReceipt->refresh());
                        $postMovements->execute($goodsReceipt->refresh());
                    }
                : null,
            );
        });

        return (new GoodsReceiptResource($this->loadResourceRelations($goodsReceipt)))->response()->setStatusCode(201);
    }

    public function show(GoodsReceipt $goodsReceipt): JsonResponse
    {
        return (new GoodsReceiptResource($this->loadResourceRelations($goodsReceipt)))->response();
    }

    public function update(
        UpdateGoodsReceiptRequest $request,
        GoodsReceipt $goodsReceipt,
        SyncGoodsReceiptItemsAction $syncItems,
        PostGoodsReceiptJournalAction $postJournal,
        PostGoodsReceiptMovementsAction $postMovements,
        StockPostingService $stockPosting,
        PurchaseOrderReceiptService $purchaseOrderReceipts,
        ReverseDocumentJournalAction $reverseJournal,
        EnsurePurchaseOrderAllowsConfirmedReceiptAction $guardPurchaseOrder,
        EnsurePurchaseOrderLineNotOverReceivedAction $guardPurchaseOrderLines,
        EnsureStoredItemsAcceptedWithinReceivedAction $guardStoredItems,
    ): JsonResponse {
        $validated = $request->validated();
        // Cek versi sebelum efek samping apa pun (stok/jurnal/PO) (T5C2-PR2, #1369).
        StaleRecordGuard::assertNotStale($goodsReceipt, $validated);
        unset($validated[StaleRecordGuard::FIELD]);

        $items = $validated['items'] ?? null;
        unset($validated['items']);

        $isNewlyConfirmed = ($validated['status'] ?? null) === 'confirmed' && $goodsReceipt->confirmed_at === null;
        $isCancellingConfirmed = ($validated['status'] ?? null) === 'cancelled'
            && ($goodsReceipt->status === 'confirmed' || $goodsReceipt->journal_entry_id !== null);

        if ($isNewlyConfirmed) {
            $validated['confirmed_by'] = Auth::id();
            $validated['confirmed_at'] = now()->toIso8601String();
        }

        if ($isCancellingConfirmed) {
            // Issue #356 baris 3: GR confirmed yang dibatalkan harus membalik stok
            // dan received qty PO. Issue #375: jurnal GR ikut dibalik. Semuanya dalam
            // satu transaksi dengan perubahan status (lihat CancelsPostedDocuments).
            $this->cancelPostedDocument(
                document: $goodsReceipt,
                attributes: UpdateGoodsReceiptData::fromArray($validated)->toArray(),
                blockers: [
                    [
                        static fn (GoodsReceipt $receipt): bool => SupplierReturn::query()
                            ->where('goods_receipt_id', $receipt->id)
                            ->where('status', 'confirmed')
                            ->exists(),
                        __('Goods receipt still has active supplier returns. Cancel them before cancelling.'),
                    ],
                    [
                        static fn (GoodsReceipt $receipt): bool => SupplierBill::query()
                            ->where('goods_receipt_id', $receipt->id)
                            ->whereNotIn('status', ['cancelled', 'void'])
                            ->exists(),
                        __('Goods receipt still has active supplier bills. Cancel them before cancelling.'),
                    ],
                    [
                        function (GoodsReceipt $receipt): bool {
                            if ($this->goodsReceiptReferencedBySupplierBillLines($receipt)) {
                                throw ApiErrorException::translated(
                                    422,
                                    'three_way_match.gr_referenced_by_bill',
                                    'three_way_match.gr_referenced_by_bill',
                                );
                            }

                            return false;
                        },
                        __('three_way_match.gr_referenced_by_bill'),
                    ],
                ],
                reference: (string) $goodsReceipt->gr_number,
                label: 'Goods Receipt',
                reverseJournal: $reverseJournal,
                release: static function (Model $receipt) use ($stockPosting, $purchaseOrderReceipts): void {
                    if (! $receipt instanceof GoodsReceipt) {
                        return;
                    }

                    $stockPosting->reverseDocument(GoodsReceipt::class, $receipt->id, 'goods_receipt');
                    $purchaseOrderReceipts->syncFromGoodsReceipt($receipt->refresh());
                },
            );

            return (new GoodsReceiptResource($this->loadResourceRelations($goodsReceipt)))->response();
        }

        DB::transaction(function () use (
            $goodsReceipt,
            $validated,
            $items,
            $isNewlyConfirmed,
            $guardPurchaseOrder,
            $guardPurchaseOrderLines,
            $guardStoredItems,
            $syncItems,
            $postJournal,
            $postMovements,
            $stockPosting,
            $purchaseOrderReceipts,
        ): void {
            // GR yang sudah confirmed tetap sah; aturan PO hanya berlaku saat GR baru dikonfirmasi.
            // Konfirmasi memakai item yang tersimpan bila payload tidak membawa items (butir 1 review).
            if ($isNewlyConfirmed) {
                if ($items === null) {
                    $guardStoredItems->execute($goodsReceipt->id);
                }

                $purchaseOrderId = $validated['purchase_order_id'] ?? $goodsReceipt->purchase_order_id;
                $guardPurchaseOrder->execute((int) $purchaseOrderId);
                $guardPurchaseOrderLines->execute(
                    (int) $purchaseOrderId,
                    is_array($items) ? $items : $goodsReceipt->items()->get()->toArray(),
                );
            }

            // Edit item GR confirmed: qty baru dihitung terhadap GR lain, bukan GR ini (qty lama dibalik).
            if (! $isNewlyConfirmed && $goodsReceipt->status === 'confirmed' && is_array($items)) {
                $guardPurchaseOrderLines->execute(
                    (int) $goodsReceipt->purchase_order_id,
                    $items,
                    $goodsReceipt->id,
                );
            }

            $this->updateWithSyncedItems(
                model: $goodsReceipt,
                attributes: $validated,
                items: $items,
                payloadResolver: static function (array $attributes): array {
                    return UpdateGoodsReceiptData::fromArray($attributes)->toArray();
                },
                syncItems: function (GoodsReceipt $goodsReceipt, array $items) use ($syncItems): void {
                    $syncItems->execute($goodsReceipt, $items);
                },
                afterCommit: $isNewlyConfirmed
                    // Jurnal gagal (COA/periode) melempar ValidationException: transaksi dibatalkan,
                    // dokumen dan stok tidak berubah (Issue #416).
                    ? function (GoodsReceipt $goodsReceipt) use ($postJournal): void {
                        $postJournal->execute($goodsReceipt->refresh());
                    }
                : null,
            );

            // Issue #416: dokumen, jurnal, dan stok satu transaksi; bila salah satu ditolak
            // (422), tidak ada yang berubah.
            if ($isNewlyConfirmed) {
                $postMovements->execute($goodsReceipt->refresh());
            } elseif ($goodsReceipt->status === 'confirmed' && is_array($items)) {
                // Issue #356: item GR confirmed diedit setelah posting. Movement lama dibalik
                // (histori tetap), lalu item baru diposting ulang.
                $stockPosting->editDocument(
                    GoodsReceipt::class,
                    $goodsReceipt->id,
                    'goods_receipt',
                    fn () => $postMovements->execute($goodsReceipt->refresh()),
                );
                $purchaseOrderReceipts->syncFromGoodsReceipt($goodsReceipt);
            }
        });

        return (new GoodsReceiptResource($this->loadResourceRelations($goodsReceipt)))->response();
    }

    public function destroy(GoodsReceipt $goodsReceipt): JsonResponse
    {
        return $this->destroyDraftDocument($goodsReceipt);
    }

    public function itemOptions(
        GoodsReceipt $goodsReceipt,
        ListGoodsReceiptItemOptionsAction $action,
        Request $request,
    ): JsonResponse {
        return response()->json(['data' => $action->execute(
            $goodsReceipt,
            $request->string('search')->toString() ?: null,
            $request->integer('current_line_id') ?: null,
            $request->integer('supplier_return_id') ?: null,
        )]);
    }

    public function export(ExportGoodsReceiptRequest $request, ExportGoodsReceiptsAction $action): JsonResponse
    {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }

    protected function resourceRelations(): array
    {
        return [
            'purchaseOrder.supplier',
            'warehouse',
            'receiver',
            'confirmer',
            'creator',
            'items.product',
            'items.unit',
        ];
    }

    protected function payloadReferences(): array
    {
        return [
            'purchase_order_id' => PurchaseOrder::class,
            'received_by' => Employee::class,
            'items.*.product_id' => Product::class,
        ];
    }

    private function goodsReceiptReferencedBySupplierBillLines(GoodsReceipt $receipt): bool
    {
        $items = $receipt->items()->get(['id', 'purchase_order_item_id']);
        $grItemIds = $items->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        if ($grItemIds !== [] && SupplierBillItem::query()
            ->whereIn('goods_receipt_item_id', $grItemIds)
            ->whereHas('supplierBill', fn ($query) => $query->whereNotIn('status', ['cancelled', 'void']))
            ->exists()) {
            return true;
        }

        $poItemIds = $items->pluck('purchase_order_item_id')
            ->filter(static fn ($id): bool => $id !== null)
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        foreach ($poItemIds as $poItemId) {
            $remaining = $this->remainingConfirmedNetReceivedQty($poItemId, (int) $receipt->id);
            $billed = $this->postedBilledQty($poItemId);

            if (bccomp($billed, $remaining, 4) > 0) {
                return true;
            }
        }

        return false;
    }

    private function remainingConfirmedNetReceivedQty(int $poItemId, int $excludeGoodsReceiptId): string
    {
        $rows = GoodsReceiptItem::query()
            ->select(['goods_receipt_items.id as id', 'goods_receipt_items.quantity_accepted as quantity_accepted'])
            ->join('goods_receipts', 'goods_receipts.id', '=', 'goods_receipt_items.goods_receipt_id')
            ->where('goods_receipts.status', 'confirmed')
            ->where('goods_receipts.id', '!=', $excludeGoodsReceiptId)
            ->where('goods_receipt_items.purchase_order_item_id', $poItemId)
            ->get();

        $accepted = '0.0000';
        $grItemIds = [];

        foreach ($rows as $row) {
            $accepted = bcadd($accepted, $this->decQty($row->quantity_accepted), 4);
            $grItemIds[] = (int) $row->id;
        }

        $returned = '0.0000';

        if ($grItemIds !== []) {
            $returnRows = SupplierReturnItem::query()
                ->join('supplier_returns', 'supplier_returns.id', '=', 'supplier_return_items.supplier_return_id')
                ->where('supplier_returns.status', 'confirmed')
                ->whereIn('supplier_return_items.goods_receipt_item_id', $grItemIds)
                ->pluck('supplier_return_items.quantity_returned');

            foreach ($returnRows as $quantity) {
                $returned = bcadd($returned, $this->decQty($quantity), 4);
            }
        }

        $net = bcsub($accepted, $returned, 4);

        return bccomp($net, '0', 4) < 0 ? '0.0000' : $net;
    }

    private function postedBilledQty(int $poItemId): string
    {
        $rows = SupplierBillItem::query()
            ->join('supplier_bills', 'supplier_bills.id', '=', 'supplier_bill_items.supplier_bill_id')
            ->where('supplier_bill_items.purchase_order_item_id', $poItemId)
            ->whereIn('supplier_bills.status', ['confirmed', 'partially_paid', 'overdue', 'paid'])
            ->pluck('supplier_bill_items.quantity');

        $total = '0.0000';

        foreach ($rows as $quantity) {
            $total = bcadd($total, $this->decQty($quantity), 4);
        }

        return $total;
    }

    private function decQty(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '0.0000';
        }

        return bcadd((string) $value, '0', 4);
    }
}

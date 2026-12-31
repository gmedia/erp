<?php

namespace App\Services;

use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Exceptions\ApiErrorException;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\DocumentLotAllocation;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\LandedCost;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\PosRefund;
use App\Models\PosRefundItem;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Models\ProductionOrderOutput;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\StockMovementLot;
use App\Models\StockTransfer;
use App\Models\SubcontractOrder;
use App\Models\SupplierReturn;
use App\Models\Warehouse;
use App\Services\Inventory\SalesBackorderFillQueue;
use App\Services\Inventory\SalesLineStockQuantity;
use App\Services\Wms\AllocateStockLotsService;
use App\Services\Wms\BinAllocationService;
use App\Support\Accounting\BcMath;
use App\Support\Database\TransactionRetrier;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Single source of truth for stock posting.
 *
 * Every document that changes stock (goods receipt, supplier return, stock
 * adjustment, stock transfer dispatch/receive) goes through here so that the
 * movement ledger, `balance_after` chain and derived stock snapshots stay
 * consistent (W7-04). Balance is recomputed from the ledger in
 * (moved_at, id) order, which is the ordering every report relies on.
 */
class StockPostingService
{
    /**
     * Pembalik karena dokumen dibatalkan: bertanggal saat pembatalan (Issue #372).
     */
    public const TRIGGER_CANCEL = 'cancel';

    /**
     * Pembalik karena dokumen diedit: bertanggal movement asli (Issue #372).
     */
    public const TRIGGER_EDIT = 'edit';

    /**
     * Pengeluaran komponen ke subkontraktor (T6B-PR5, #1343).
     */
    public const SUBCONTRACT_ISSUE = 'subcontract_issue';

    /**
     * Movement nilai landed cost (T2B-PR7, #1015): tanpa perubahan kuantitas fisik.
     */
    private const LANDED_COST_VALUE_TYPES = ['landed_cost_adjustment', 'landed_cost_reversal'];

    /**
     * Pembalik output produksi (T4B-PR3b, #1094): keluar pada biaya output asli, bukan rata-rata berjalan.
     */
    private const PRODUCTION_OUTPUT_REVERSAL = 'production_output_reversal';

    /**
     * Batas atas kolom decimal(15,2): nilai di atas ini ditolak 422, bukan 500 dari basis data.
     */
    private const MAX_DECIMAL_15_2 = '9999999999999.99';

    private readonly AllocateStockLotsService $lotAllocator;

    private readonly BinAllocationService $binAllocator;

    private readonly SalesLineStockQuantity $salesQuantities;

    private readonly SalesBackorderFillQueue $backorderFills;

    /**
     * Alokasi lot/serial (T2B-PR2, #998) bersifat aditif: produk `tracking_mode = none`
     * tidak menyentuh tabel lot/serial sama sekali. Alokasi bin (T5C1-PR3, #1311) juga aditif:
     * baris tanpa `warehouse_bin_id` tetap diposting di level gudang seperti sebelumnya.
     */
    public function __construct(
        ?AllocateStockLotsService $lotAllocator = null,
        ?BinAllocationService $binAllocator = null,
        ?SalesLineStockQuantity $salesQuantities = null,
        ?SalesBackorderFillQueue $backorderFills = null,
    ) {
        $this->lotAllocator = $lotAllocator ?? app(AllocateStockLotsService::class);
        $this->binAllocator = $binAllocator ?? app(BinAllocationService::class);
        $this->salesQuantities = $salesQuantities ?? app(SalesLineStockQuantity::class);
        $this->backorderFills = $backorderFills ?? app(SalesBackorderFillQueue::class);
    }

    /**
     * Rebuild the `balance_after` chain for one or more product+warehouse
     * scopes. Pass null to rebuild every scope.
     *
     * Semua dokumen stok melewati method ini setelah movement-nya tercatat, jadi pengisian kekurangan pesanan (#2261)
     * diminta dari sini. Rebuild penuh hanya untuk pemeliharaan dan tidak memintanya.
     *
     * @param  array<int, array{0:int,1:int}>|null  $scopes
     */
    public function rebuildBalances(?array $scopes = null): void
    {
        // Scope kosong berarti tidak ada yang perlu dihitung ulang; jangan jatuh ke full-table scan.
        if ($scopes === []) {
            return;
        }

        $query = StockMovement::query();

        if ($scopes !== null) {
            $query->where(function ($outer) use ($scopes): void {
                foreach ($scopes as [$productId, $warehouseId]) {
                    $outer->orWhere(function ($inner) use ($productId, $warehouseId): void {
                        $inner->where('product_id', $productId)
                            ->where('warehouse_id', $warehouseId);
                    });
                }
            });
        }

        $grouped = $query
            ->orderBy('product_id')
            ->orderBy('warehouse_id')
            ->orderBy('moved_at')
            ->orderBy('id')
            ->get()
            ->groupBy(fn (StockMovement $movement): string => $movement->product_id . ':' . $movement->warehouse_id);

        $stocked = [];

        foreach ($grouped as $movements) {
            // BCMath murni: kuantitas skala 2, rata-rata biaya dibawa skala 8 dan dibulatkan ke 2 saat disimpan.
            $balance = '0.00';
            $averageCost = '0.00000000';

            foreach ($movements as $movement) {
                $quantityIn = bcadd((string) $movement->quantity_in, '0', 2);
                $quantityOut = bcadd((string) $movement->quantity_out, '0', 2);

                // Issue #495: rata-rata tertimbang bergerak per produk+gudang.
                // Masuk: avg baru = (saldo_positif × avg_lama + qty_masuk × biaya_masuk)
                //        / (saldo_positif + qty_masuk).
                // Keluar: dinilai dengan avg berjalan (unit_cost = avg) dan avg tidak berubah.
                $positiveBalance = bccomp($balance, '0', 2) > 0 ? $balance : '0.00';

                // T2B-PR7 (#1015): landed cost mengubah nilai, bukan kuantitas. Saldo kuantitas tidak
                // berubah; hanya rata-rata biaya yang naik (adjustment) atau turun (reversal).
                if (in_array($movement->movement_type, self::LANDED_COST_VALUE_TYPES, true)) {
                    $valueDelta = bcadd((string) $movement->unit_cost, '0', 2);

                    if (bccomp($positiveBalance, '0', 2) > 0 && bccomp($valueDelta, '0', 2) > 0) {
                        $poolValue = bcmul($positiveBalance, $averageCost, 8);
                        $newPool = $movement->movement_type === 'landed_cost_adjustment'
                            ? bcadd($poolValue, $valueDelta, 8)
                            : bcsub($poolValue, $valueDelta, 8);
                        $averageCost = bccomp($newPool, '0', 8) < 0
                            ? '0.00000000'
                            : bcdiv($newPool, $positiveBalance, 8);
                    }

                    $this->persistBalanceChain($movement, $balance, $averageCost);

                    continue;
                }

                if (bccomp($quantityIn, '0', 2) > 0) {
                    $unitCostIn = bcadd((string) $movement->unit_cost, '0', 2);
                    $totalQuantity = bcadd($positiveBalance, $quantityIn, 2);
                    $averageCost = bccomp($totalQuantity, '0', 2) > 0
                        ? bcdiv(
                            bcadd(bcmul($positiveBalance, $averageCost, 8), bcmul($quantityIn, $unitCostIn, 8), 8),
                            $totalQuantity,
                            8,
                        )
                        : bcadd($unitCostIn, '0', 8);
                } elseif (bccomp($quantityOut, '0', 2) > 0) {
                    if ($movement->movement_type === self::PRODUCTION_OUTPUT_REVERSAL) {
                        // Pembalik output produksi mempertahankan biaya aslinya dan mengeluarkan nilai itu
                        // dari pool rata-rata, sehingga valuasi stok selalu sama dengan jurnal 11300.
                        $averageCost = $this->averageAfterOutputReversal($positiveBalance, $averageCost, $quantityOut, (string) $movement->unit_cost);
                    } else {
                        $movement->unit_cost = BcMath::round($averageCost, 2);
                    }
                }

                $balance = bcsub(bcadd($balance, $quantityIn, 2), $quantityOut, 2);

                $this->persistBalanceChain($movement, $balance, $averageCost);
            }

            if (bccomp($balance, '0', 2) > 0) {
                $stocked[] = [(int) $movements->first()->product_id, (int) $movements->first()->warehouse_id];
            }
        }

        if ($scopes !== null) {
            $this->backorderFills->afterCommit($stocked);
        }
    }

    public function postGoodsReceipt(GoodsReceipt $goodsReceipt): void
    {
        if ($goodsReceipt->status !== 'confirmed') {
            return;
        }

        $goodsReceipt->load('items.product');
        $scopes = [];
        $companyId = $goodsReceipt->company_id !== null
            ? (int) $goodsReceipt->company_id
            : StockMovement::companyIdFromWarehouse((int) $goodsReceipt->warehouse_id);

        // T5C1-PR3: bin eksplisit tetap divalidasi saat posting (defense-in-depth) agar perubahan
        // gudang/status bin setelah draft tidak menghasilkan pergerakan di bin yang salah.
        foreach ($goodsReceipt->items as $item) {
            if ($item->warehouse_bin_id !== null) {
                $this->binAllocator->assertPutawayBinUsable(
                    (int) $item->warehouse_bin_id,
                    (int) $goodsReceipt->warehouse_id,
                    $companyId,
                );
            }
        }

        foreach ($goodsReceipt->items as $item) {
            $quantity = $item->toStockQuantity($this->decimalString((string) $item->quantity_accepted));

            if (bccomp($quantity, '0', 4) <= 0) {
                continue;
            }

            $movement = $this->record([
                'movement_type' => 'goods_receipt',
                'reference_type' => GoodsReceipt::class,
                'reference_id' => $goodsReceipt->id,
                'reference_number' => $goodsReceipt->gr_number,
                'source_line_id' => (int) $item->id,
                'warehouse_id' => (int) $goodsReceipt->warehouse_id,
                'warehouse_bin_id' => $item->warehouse_bin_id !== null ? (int) $item->warehouse_bin_id : null,
                'product_id' => (int) $item->product_id,
                'quantity_in' => $quantity,
                'quantity_out' => 0,
                'unit_cost' => $item->toStockUnitCost((string) $item->unit_price),
                'notes' => $goodsReceipt->notes,
                'moved_at' => $goodsReceipt->receipt_date->copy()->startOfDay(),
                'created_by' => $goodsReceipt->confirmed_by ?? Auth::id(),
            ], $item->product);

            $this->allocateLots($movement, 'inbound', 'goods_receipt_items', (int) $item->id);

            $scopes[] = [(int) $item->product_id, (int) $goodsReceipt->warehouse_id];
        }

        $this->rebuildBalances($scopes);
    }

    /**
     * Penerimaan barang jadi subkontrak (T6B-PR6, #1344): movement masuk `goods_receipt` per baris
     * barang diterima, dihitung murni dengan BCMath (kuantitas & biaya dibulatkan ke skala ledger 2).
     * Lot/serial dialokasikan lewat {@see AllocateStockLotsService} seperti penerimaan pembelian.
     */
    public function postSubcontractFinishedGoodsReceipt(GoodsReceipt $goodsReceipt, ?int $warehouseBinId = null): void
    {
        if ($goodsReceipt->status !== 'confirmed') {
            return;
        }

        $goodsReceipt->loadMissing('items.product');
        $scopes = [];

        foreach ($goodsReceipt->items as $item) {
            $quantity = BcMath::round($this->decimalString((string) $item->quantity_accepted), 2);

            if (bccomp($quantity, '0', 2) <= 0) {
                continue;
            }

            $movement = $this->record([
                'movement_type' => 'goods_receipt',
                'reference_type' => GoodsReceipt::class,
                'reference_id' => $goodsReceipt->id,
                'reference_number' => $goodsReceipt->gr_number,
                'source_line_id' => (int) $item->id,
                'warehouse_id' => (int) $goodsReceipt->warehouse_id,
                'warehouse_bin_id' => $warehouseBinId,
                'product_id' => (int) $item->product_id,
                'quantity_in' => $quantity,
                'quantity_out' => '0',
                'unit_cost' => BcMath::round($this->decimalString((string) $item->unit_price), 2),
                'notes' => $goodsReceipt->notes,
                'moved_at' => $goodsReceipt->receipt_date->copy()->startOfDay(),
                'created_by' => $goodsReceipt->confirmed_by ?? Auth::id(),
            ], $item->product);

            $this->allocateLots($movement, 'inbound', 'goods_receipt_items', (int) $item->id);

            $scopes[] = [(int) $item->product_id, (int) $goodsReceipt->warehouse_id];
        }

        $this->rebuildBalances($scopes);
    }

    public function postSupplierReturn(SupplierReturn $supplierReturn): void
    {
        if ($supplierReturn->status !== 'confirmed') {
            return;
        }

        $supplierReturn->load('items.product');
        $scopes = [];

        foreach ($supplierReturn->items as $item) {
            $quantity = $item->toStockQuantity($this->decimalString((string) $item->quantity_returned));

            if (bccomp($quantity, '0', 4) <= 0) {
                continue;
            }

            $movement = $this->record([
                'movement_type' => 'supplier_return',
                'reference_type' => SupplierReturn::class,
                'reference_id' => $supplierReturn->id,
                'reference_number' => $supplierReturn->return_number,
                'source_line_id' => (int) $item->id,
                'warehouse_id' => (int) $supplierReturn->warehouse_id,
                'product_id' => (int) $item->product_id,
                'quantity_in' => 0,
                'quantity_out' => $quantity,
                'unit_cost' => $item->toStockUnitCost((string) $item->unit_price),
                'notes' => $supplierReturn->notes,
                'moved_at' => $supplierReturn->return_date->copy()->startOfDay(),
                'created_by' => $supplierReturn->confirmed_by ?? Auth::id(),
            ], $item->product);

            $this->allocateLots($movement, 'outbound', 'supplier_return_items', (int) $item->id);

            $scopes[] = [(int) $item->product_id, (int) $supplierReturn->warehouse_id];
        }

        $this->rebuildBalances($scopes);
    }

    public function postStockAdjustment(StockAdjustment $stockAdjustment): void
    {
        if ($stockAdjustment->status !== 'approved') {
            return;
        }

        $stockAdjustment->load('items.product');
        $scopes = [];

        foreach ($stockAdjustment->items as $item) {
            $quantity = $this->decimalString((string) $item->quantity_adjusted);
            $positive = bccomp($quantity, '0', 4) > 0;
            $negative = bccomp($quantity, '0', 4) < 0;

            if (! $positive && ! $negative) {
                continue;
            }

            $movement = $this->record([
                'movement_type' => $positive ? 'adjustment_in' : 'adjustment_out',
                'reference_type' => StockAdjustment::class,
                'reference_id' => $stockAdjustment->id,
                'reference_number' => $stockAdjustment->adjustment_number,
                'source_line_id' => (int) $item->id,
                'warehouse_id' => (int) $stockAdjustment->warehouse_id,
                'product_id' => (int) $item->product_id,
                'quantity_in' => $positive ? $quantity : '0',
                'quantity_out' => $negative ? bcsub('0', $quantity, 4) : '0',
                'unit_cost' => $item->unit_cost,
                'notes' => $stockAdjustment->notes,
                'moved_at' => $stockAdjustment->adjustment_date->copy()->startOfDay(),
                'created_by' => $stockAdjustment->approved_by ?? Auth::id(),
            ], $item->product);

            $this->allocateLots(
                $movement,
                $positive ? 'inbound' : 'outbound',
                'stock_adjustment_items',
                (int) $item->id,
            );

            $scopes[] = [(int) $item->product_id, (int) $stockAdjustment->warehouse_id];
        }

        $this->rebuildBalances($scopes);
    }

    /**
     * Saldo awal persediaan hasil cutover (T7A-PR4, #1600): satu movement masuk `adjustment_in` per baris
     * staging, bertanggal tanggal cutover (periode/tahun fiskal tetap dijaga `record()`), dengan alokasi
     * lot/serial eksplisit dari dokumen `$lotDocumentType` / `$sourceLineId`. Idempoten per
     * (referensi, baris sumber, gudang, produk) karena `record()` meng-upsert.
     *
     * Pembalik memakai `reverseDocument($referenceType, $referenceId, 'adjustment', ...)`.
     */
    public function postOpeningBalance(
        Product $product,
        int $warehouseId,
        ?int $warehouseBinId,
        string $quantity,
        string $unitCost,
        CarbonInterface $movedAt,
        string $referenceType,
        int $referenceId,
        string $referenceNumber,
        int $sourceLineId,
        string $lotDocumentType,
        ?int $createdBy = null,
        ?string $notes = null,
    ): StockMovement {
        $movement = $this->record([
            'movement_type' => 'adjustment_in',
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'reference_number' => $referenceNumber,
            'source_line_id' => $sourceLineId,
            'warehouse_id' => $warehouseId,
            'warehouse_bin_id' => $warehouseBinId,
            'product_id' => (int) $product->id,
            'quantity_in' => BcMath::round($this->decimalString($quantity), 2),
            'quantity_out' => 0,
            'unit_cost' => BcMath::round($this->decimalString($unitCost), 2),
            'notes' => $notes,
            'moved_at' => $movedAt->copy()->startOfDay(),
            'created_by' => $createdBy ?? Auth::id(),
        ], $product);

        $this->allocateLots($movement, 'inbound', $lotDocumentType, $sourceLineId);
        $this->rebuildBalances([[(int) $product->id, $warehouseId]]);

        return $movement->refresh();
    }

    /**
     * Dispatch moves stock out of the source warehouse. Posted once the
     * transfer is in transit (or already received).
     */
    public function postStockTransferDispatch(StockTransfer $stockTransfer): void
    {
        if (! in_array($stockTransfer->status, ['in_transit', 'received'], true)) {
            return;
        }

        $stockTransfer->load('items.product');
        $scopes = [];

        foreach ($stockTransfer->items as $item) {
            $quantity = $this->decimalString((string) $item->quantity);

            if (bccomp($quantity, '0', 4) <= 0) {
                continue;
            }

            $movement = $this->record([
                'movement_type' => 'transfer_out',
                'reference_type' => StockTransfer::class,
                'reference_id' => $stockTransfer->id,
                'reference_number' => $stockTransfer->transfer_number,
                'source_line_id' => (int) $item->id,
                'warehouse_id' => (int) $stockTransfer->from_warehouse_id,
                'product_id' => (int) $item->product_id,
                'quantity_in' => 0,
                'quantity_out' => $quantity,
                'unit_cost' => $item->unit_cost,
                'notes' => $stockTransfer->notes,
                'moved_at' => $stockTransfer->transfer_date->copy()->startOfDay(),
                'created_by' => $stockTransfer->shipped_by ?? Auth::id(),
            ], $item->product);

            $this->allocateLots($movement, 'outbound', 'stock_transfer_items', (int) $item->id);

            $scopes[] = [(int) $item->product_id, (int) $stockTransfer->from_warehouse_id];
        }

        $this->rebuildBalances($scopes);
    }

    /**
     * Receive moves stock into the destination warehouse.
     */
    public function postStockTransferReceive(StockTransfer $stockTransfer): void
    {
        if ($stockTransfer->status !== 'received') {
            return;
        }

        $stockTransfer->load('items.product');
        $scopes = [];

        foreach ($stockTransfer->items as $item) {
            $quantity = $this->decimalString((string) $item->quantity_received);

            if (bccomp($quantity, '0', 4) <= 0) {
                continue;
            }

            $movement = $this->record([
                'movement_type' => 'transfer_in',
                'reference_type' => StockTransfer::class,
                'reference_id' => $stockTransfer->id,
                'reference_number' => $stockTransfer->transfer_number,
                'source_line_id' => (int) $item->id,
                'warehouse_id' => (int) $stockTransfer->to_warehouse_id,
                'product_id' => (int) $item->product_id,
                'quantity_in' => $quantity,
                'quantity_out' => 0,
                // Issue #495: biaya kirim = avg asal saat dispatch (transfer_out baris yang sama),
                // bukan item.unit_cost (isian form). Data lama tanpa dispatch memakai avg asal saat itu.
                'unit_cost' => $this->transferShipmentUnitCost($stockTransfer, $item),
                'notes' => $stockTransfer->notes,
                'moved_at' => ($stockTransfer->received_at ?? $stockTransfer->transfer_date)->copy()->startOfDay(),
                'created_by' => $stockTransfer->received_by ?? Auth::id(),
            ], $item->product);

            $this->allocateLots($movement, 'inbound', 'stock_transfer_receive_items', (int) $item->id);

            $scopes[] = [(int) $item->product_id, (int) $stockTransfer->to_warehouse_id];
        }

        $this->rebuildBalances($scopes);
    }

    /**
     * Biaya per unit diambil dari moving average setelah rebuild dan disimpan ke item sebagai dasar HPP.
     *
     * @return Collection<int, DeliveryOrderItem>
     */
    public function postDeliveryOrder(DeliveryOrder $deliveryOrder): Collection
    {
        $deliveryOrder->loadMissing('items.salesOrderItem', 'items.product', 'warehouse');

        $movedAt = $deliveryOrder->delivery_date->copy()->startOfDay();
        $this->assertDeliveryFiscalYearOpen($deliveryOrder, $movedAt);

        $outflows = [];
        $binOutflows = [];
        $stockQuantities = [];

        foreach ($deliveryOrder->items as $item) {
            $quantity = $this->decimalString($this->salesQuantities->toDispatch($item));
            $stockQuantities[$item->id] = $quantity;

            if (bccomp($quantity, '0', 4) > 0) {
                $outflows[] = [(int) $item->product_id, (int) $deliveryOrder->warehouse_id, $quantity];

                // T5C1-PR3: baris ber-bin wajib punya saldo bin cukup saat dispatch (bukan hanya
                // saldo gudang), dan bin harus tetap pickable.
                if ($item->warehouse_bin_id !== null) {
                    $binOutflows[] = [
                        (int) $item->product_id,
                        (int) $deliveryOrder->warehouse_id,
                        (int) $item->warehouse_bin_id,
                        $quantity,
                    ];
                }
            }
        }

        $this->assertNoNegativeStock($outflows);

        if ($binOutflows !== []) {
            foreach ($binOutflows as [$productId, $warehouseId, $binId]) {
                $this->binAllocator->assertPickingBinUsable($binId, $warehouseId, $deliveryOrder->company_id);
            }

            $this->binAllocator->assertBinStockSufficient($binOutflows);
        }

        $scopes = [];

        foreach ($deliveryOrder->items as $item) {
            $quantity = $stockQuantities[$item->id];

            if (bccomp($quantity, '0', 4) <= 0) {
                continue;
            }

            $movement = $this->record([
                'movement_type' => 'sales',
                'reference_type' => DeliveryOrder::class,
                'reference_id' => $deliveryOrder->id,
                'reference_number' => $deliveryOrder->delivery_number,
                'source_line_id' => (int) $item->id,
                'warehouse_id' => (int) $deliveryOrder->warehouse_id,
                'warehouse_bin_id' => $item->warehouse_bin_id !== null ? (int) $item->warehouse_bin_id : null,
                'product_id' => (int) $item->product_id,
                'quantity_in' => 0,
                'quantity_out' => $quantity,
                'unit_cost' => 0,
                'notes' => $deliveryOrder->notes,
                'moved_at' => $movedAt,
                'created_by' => $deliveryOrder->dispatched_by ?? Auth::id(),
            ], $item->product);

            $this->allocateLots($movement, 'outbound', 'delivery_order_items', (int) $item->id);

            $scopes[] = [(int) $item->product_id, (int) $deliveryOrder->warehouse_id];
        }

        $this->rebuildBalances($scopes);

        // DO backdated: saldo berjalan sejak $movedAt harus tetap >= 0 (unit_cost movement baru = 0).
        $this->assertNoNegativeStockFrom($outflows, $movedAt);

        foreach ($deliveryOrder->items as $item) {
            $quantity = $stockQuantities[$item->id];

            if (bccomp($quantity, '0', 4) <= 0) {
                continue;
            }

            $unitCost = $this->decimalString((string) StockMovement::query()
                ->where('reference_type', DeliveryOrder::class)
                ->where('reference_id', $deliveryOrder->id)
                ->where('movement_type', 'sales')
                ->where('source_line_id', (int) $item->id)
                ->value('unit_cost'));

            $item->forceFill([
                'unit_cost' => BcMath::round($unitCost, 2),
                'cogs_amount' => BcMath::round(bcmul($quantity, $unitCost, 6), 2),
            ])->save();
        }

        return $deliveryOrder->items;
    }

    /**
     * Penjualan POS native (T6C-POS-PR7, #1256): satu movement keluar `sales` per baris pesanan dari
     * gudang terminal, alokasi lot/serial FIFO/FEFO (`pos_order_items`), lalu biaya rata-rata bergerak
     * setelah rebuild ditulis balik ke baris (`allocated_quantity`, `unit_cost_snapshot`) sebagai dasar
     * jurnal HPP. Idempoten: `record()` meng-upsert per (movement_type, reference, source_line_id,
     * warehouse, product) sehingga replay checkout tidak menggandakan stok.
     *
     * @return Collection<int, PosOrderItem>
     */
    public function postPosSale(PosOrder $order, ?CarbonInterface $movedAtOverride = null): Collection
    {
        $order->loadMissing('items.product', 'warehouse');

        // Kronologis: movement POS tidak boleh disisipkan di belakang movement hari yang sama pada
        // scope (product, warehouse) — sama seperti postLandedCost() — agar unit_cost historis tidak
        // ditulis ulang oleh rebuildBalances(). Pemanggil sync offline sudah menghitung override
        // (max now/effective/movement terakhir) yang telah diverifikasi periode terbukanya.
        $baseMovedAt = $movedAtOverride !== null
            ? Carbon::instance($movedAtOverride)
            : max(now(), $order->effective_posting_date->copy()->startOfDay());
        $this->assertFiscalYearOpen($baseMovedAt);

        $outflows = [];

        foreach ($order->items as $item) {
            $quantity = $this->decimalString((string) $item->quantity);

            if (bccomp($quantity, '0', 4) > 0) {
                $outflows[] = [(int) $item->product_id, (int) $order->warehouse_id, $quantity];
            }
        }

        $this->assertNoNegativeStock($outflows);

        $scopes = [];

        foreach ($order->items as $item) {
            $quantity = $this->decimalString((string) $item->quantity);

            if (bccomp($quantity, '0', 4) <= 0) {
                continue;
            }

            $latestMovedAt = StockMovement::query()
                ->where('product_id', (int) $item->product_id)
                ->where('warehouse_id', (int) $order->warehouse_id)
                ->max('moved_at');
            $latestMovedAt = $latestMovedAt !== null ? Carbon::parse($latestMovedAt) : null;
            $movedAt = $latestMovedAt !== null && $latestMovedAt->gt($baseMovedAt)
                ? $latestMovedAt->copy()
                : $baseMovedAt->copy();

            $movement = $this->record([
                'movement_type' => 'sales',
                'reference_type' => PosOrder::class,
                'reference_id' => $order->id,
                'reference_number' => $order->order_number,
                'source_line_id' => (int) $item->id,
                'warehouse_id' => (int) $order->warehouse_id,
                'product_id' => (int) $item->product_id,
                'quantity_in' => 0,
                'quantity_out' => $quantity,
                'unit_cost' => 0,
                'notes' => $order->notes,
                'moved_at' => $movedAt,
                'created_by' => $order->cashier_user_id ?? Auth::id(),
            ], $item->product);

            // Nomor seri yang dipindai kasir menjadi alokasi dokumen eksplisit agar
            // AllocateStockLotsService::dispatchSerials() memvalidasi & mengeluarkan serial fisik
            // tersebut (bukan auto-pick FIFO). Sync offline sudah membuat alokasi parsial lebih dulu
            // (hanya serial yang benar-benar teralokasi); jangan menimpanya dengan daftar pindaian
            // penuh agar alokasi parsial tidak berubah menjadi 422 serial_insufficient.
            if ($item->product->usesSerialTracking() && ! empty($item->scanned_serial_numbers)) {
                $hasAllocations = DocumentLotAllocation::query()
                    ->where('document_item_type', 'pos_order_items')
                    ->where('document_item_id', (int) $item->id)
                    ->exists();

                if (! $hasAllocations) {
                    foreach ($item->scanned_serial_numbers as $serialNumber) {
                        DocumentLotAllocation::query()->create([
                            'document_item_type' => 'pos_order_items',
                            'document_item_id' => (int) $item->id,
                            'serial_number' => (string) $serialNumber,
                            'quantity' => '1',
                        ]);
                    }
                }
            }

            $this->allocateLots($movement, 'outbound', 'pos_order_items', (int) $item->id);

            $scopes[] = [(int) $item->product_id, (int) $order->warehouse_id];
        }

        $this->rebuildBalances($scopes);

        // Checkout online non-sync: kekurangan stok harus ditolak bersih, bukan meninggalkan saldo negatif.
        $this->assertNoNegativeStockFrom($outflows, $baseMovedAt);

        foreach ($order->items as $item) {
            $quantity = $this->decimalString((string) $item->quantity);

            if (bccomp($quantity, '0', 4) <= 0) {
                continue;
            }

            $unitCost = StockMovement::query()
                ->where('reference_type', PosOrder::class)
                ->where('reference_id', $order->id)
                ->where('movement_type', 'sales')
                ->where('source_line_id', (int) $item->id)
                ->where('warehouse_id', (int) $order->warehouse_id)
                ->where('product_id', (int) $item->product_id)
                ->value('unit_cost');

            $item->forceFill([
                'allocated_quantity' => $quantity,
                'unit_cost_snapshot' => BcMath::round((string) ($unitCost ?? '0'), 2),
            ])->save();
        }

        return $order->items;
    }

    /**
     * Retur penjualan (T1B-PR8): barang kembali ke gudang penerima (movement `sales_return`, masuk).
     * Biaya per unit = HPP baris DO asal bila ada, lalu moving average produk+gudang.
     */
    public function postSalesReturn(SalesReturn $salesReturn): void
    {
        $salesReturn->loadMissing(['items.deliveryOrderItem', 'items.product']);

        $movedAt = $salesReturn->return_date->copy()->startOfDay();
        $this->assertFiscalYearOpen($movedAt);

        $scopes = [];

        foreach ($salesReturn->items as $item) {
            $quantity = $this->decimalString($this->salesQuantities->toReturn($item));

            if (bccomp($quantity, '0', 4) <= 0) {
                $item->forceFill(['cogs_amount' => 0])->save();

                continue;
            }

            // Biaya yang benar-benar dipakai (termasuk fallback moving average) ditulis balik ke baris
            // retur SEBELUM jurnal HPP pembalik berjalan, agar cogs_amount baris = nilai jurnal & stok.
            $unitCost = $this->salesReturnUnitCost($salesReturn, $item);

            $movement = $this->record([
                'movement_type' => 'sales_return',
                'reference_type' => SalesReturn::class,
                'reference_id' => $salesReturn->id,
                'reference_number' => $salesReturn->return_number,
                'source_line_id' => (int) $item->id,
                'warehouse_id' => (int) $salesReturn->warehouse_id,
                'product_id' => (int) $item->product_id,
                'quantity_in' => $quantity,
                'quantity_out' => 0,
                'unit_cost' => $unitCost,
                'notes' => $salesReturn->notes,
                'moved_at' => $movedAt,
                'created_by' => $salesReturn->confirmed_by ?? Auth::id(),
            ], $item->product);

            $this->allocateLots($movement, 'inbound', 'sales_return_items', (int) $item->id);

            $item->forceFill([
                'unit_cost' => $unitCost,
                'cogs_amount' => BcMath::round(bcmul($quantity, $this->decimalString((string) $unitCost), 6), 2),
            ])->save();

            $scopes[] = [(int) $item->product_id, (int) $salesReturn->warehouse_id];
        }

        $this->rebuildBalances($scopes);
    }

    /**
     * Retur produk POS native (T6C-POS-PR9, #1260): barang yang dikembalikan pelanggan masuk kembali
     * ke gudang terminal sebagai movement `pos_return`. Hanya kuantitas fisik yang benar-benar keluar
     * gudang (`allocated_quantity` tersisa + varians yang sudah direkonsiliasi) yang menghasilkan
     * movement; porsi shortage diserap RefundPosOrderAction ke `pos_stock_variances` tanpa stok hantu.
     *
     * `moved_at` dijaga `max(now(), effective_posting_date, latest_moved_at_in_scope)` agar rebuild
     * saldo tidak menulis ulang `unit_cost` historis dan tidak memicu `422 stock.period_closed` saat
     * jurnal GL berada di periode terbuka berikutnya. Idempoten per `(PosRefund, baris pesanan)`.
     *
     * @param  array<int, string>  $physicalQuantities  pos_refund_item_id => kuantitas fisik
     */
    public function postPosRefundReturn(PosRefund $refund, array $physicalQuantities = []): void
    {
        $refund->loadMissing(['items.orderItem.product']);

        $scopes = [];
        $now = Carbon::now();
        $postingDate = $refund->effective_posting_date->format('Y-m-d');

        foreach ($refund->items as $item) {
            $quantity = $this->decimalString($physicalQuantities[(int) $item->id] ?? '0');

            if (bccomp($quantity, '0', 4) <= 0) {
                continue;
            }

            if (bccomp($quantity, (string) $item->quantity, 4) > 0) {
                throw ValidationException::withMessages([
                    'items' => [__('pos.refund_exceeds_order')],
                ]);
            }

            $orderItem = $item->orderItem;

            if ($orderItem === null) {
                continue;
            }

            $this->persistPosRefundLotAllocations($refund, $item, $orderItem, $quantity);

            $movement = $this->record([
                'movement_type' => 'pos_return',
                'reference_type' => PosRefund::class,
                'reference_id' => $refund->id,
                'reference_number' => $refund->refund_number,
                'source_line_id' => (int) $orderItem->id,
                'warehouse_id' => (int) $refund->warehouse_id,
                'product_id' => (int) $item->product_id,
                'quantity_in' => $quantity,
                'quantity_out' => 0,
                'unit_cost' => (string) $orderItem->unit_cost_snapshot,
                'notes' => $refund->reason,
                'moved_at' => $this->posReturnMovedAt((int) $item->product_id, (int) $refund->warehouse_id, $now, $postingDate),
                'created_by' => (int) $refund->created_by,
            ], $orderItem->product);

            $this->allocateLots($movement, 'inbound', 'pos_refund_items', (int) $item->id);
            $scopes[] = [(int) $item->product_id, (int) $refund->warehouse_id];
        }

        $this->rebuildBalances($scopes);
    }

    /**
     * Void pesanan POS selesai (T6C-POS-PR9, #1260): seluruh kuantitas yang sempat teralokasi
     * dikembalikan ke gudang terminal sebagai movement `pos_return` dengan biaya HPP historis.
     */
    public function postPosVoidReturn(PosOrder $order, int $createdBy, string $postingDate): void
    {
        $order->loadMissing('items.product');

        $scopes = [];
        $now = Carbon::now();

        foreach ($order->items as $item) {
            $quantity = $this->decimalString((string) $item->allocated_quantity);

            if (bccomp($quantity, '0', 4) <= 0) {
                continue;
            }

            $movement = $this->record([
                'movement_type' => 'pos_return',
                'reference_type' => PosOrder::class,
                'reference_id' => $order->id,
                'reference_number' => $order->order_number,
                'source_line_id' => (int) $item->id,
                'warehouse_id' => (int) $order->warehouse_id,
                'product_id' => (int) $item->product_id,
                'quantity_in' => $quantity,
                'quantity_out' => 0,
                'unit_cost' => (string) $item->unit_cost_snapshot,
                'notes' => $order->void_reason,
                'moved_at' => $this->posReturnMovedAt((int) $item->product_id, (int) $order->warehouse_id, $now, $postingDate),
                'created_by' => $createdBy,
            ], $item->product);

            // Inbound void memakai tipe dokumen sendiri: alokasi `pos_order_items` adalah alokasi
            // OUTBOUND penjualan dan tidak boleh dibaca ulang sebagai alokasi masuk.
            $this->allocateLots($movement, 'inbound', 'pos_void_items', (int) $item->id);
            $scopes[] = [(int) $item->product_id, (int) $order->warehouse_id];
        }

        $this->rebuildBalances($scopes);
    }

    /**
     * Konsumsi material produksi (T4B-PR3b, #1094): satu movement keluar `production_consume` per baris
     * material yang kuantitasnya > 0, dari gudang baris (atau gudang sumber order). Lot dipilih lewat alokasi
     * dokumen `production_order_items` (manual bila `product_lot_id` terisi, selain itu FIFO/FEFO otomatis).
     *
     * Kuantitas mengikuti kolom stok (skala 2). Biaya per unit = moving average setelah rebuild, ditulis balik
     * ke baris beserta `stock_movement_id`; `material_cost` order = jumlah biaya baris (BCMath).
     *
     * @param  array<int, string>|null  $itemQuantities  item id => kuantitas terpakai; null = kuantitas rencana
     * @return list<StockMovement>
     */
    public function postProductionConsume(ProductionOrder $order, string $issueDate, ?array $itemQuantities = null): array
    {
        $order->loadMissing('items.product');

        $movedAt = Carbon::parse($issueDate)->startOfDay();
        $this->assertFiscalYearOpen($movedAt);

        $lines = $this->productionConsumeLines($order, $itemQuantities);

        foreach ($lines as $line) {
            $this->assertProductionWarehouseOwned($order, $line['warehouse_id']);
        }

        $outflows = array_map(
            static fn (array $line): array => [(int) $line['item']->product_id, $line['warehouse_id'], $line['quantity']],
            $lines,
        );

        $this->assertNoNegativeStock($outflows);

        $scopes = [];
        $movements = [];

        foreach ($lines as $line) {
            /** @var ProductionOrderItem $item */
            $item = $line['item'];

            $movement = $this->record([
                'movement_type' => 'production_consume',
                'reference_type' => ProductionOrder::class,
                'reference_id' => $order->id,
                'reference_number' => $order->order_number,
                'source_line_id' => (int) $item->id,
                'warehouse_id' => $line['warehouse_id'],
                'product_id' => (int) $item->product_id,
                'quantity_in' => 0,
                'quantity_out' => $line['quantity'],
                'unit_cost' => 0,
                'notes' => $order->notes,
                'moved_at' => $movedAt,
                'created_by' => Auth::id(),
            ], $item->product);

            $this->recordManualProductionLot($item, $line['quantity']);
            $this->allocateLots($movement, 'outbound', 'production_order_items', (int) $item->id);

            $scopes[] = [(int) $item->product_id, $line['warehouse_id']];
            $movements[] = $movement;
        }

        $this->rebuildBalances($scopes);
        $this->assertNoNegativeStockFrom($outflows, $movedAt);

        $materialCost = '0.00';

        foreach ($lines as $index => $line) {
            /** @var ProductionOrderItem $item */
            $item = $line['item'];
            $movements[$index]->refresh();

            $unitCost = bcadd((string) $movements[$index]->unit_cost, '0', 2);
            $cost = BcMath::round(bcmul($line['quantity'], $unitCost, 6), 2);

            if (bccomp($cost, self::MAX_DECIMAL_15_2, 2) > 0) {
                throw ApiErrorException::translated(422, 'manufacturing.production_order_cost_overflow', 'manufacturing.production_order_cost_overflow');
            }

            $item->forceFill([
                'warehouse_id' => $line['warehouse_id'],
                'quantity_used' => $line['quantity'],
                'unit_cost' => $unitCost,
                'cost' => $cost,
                'stock_movement_id' => $movements[$index]->id,
            ])->save();

            $materialCost = bcadd($materialCost, $cost, 2);

            if (bccomp($materialCost, self::MAX_DECIMAL_15_2, 2) > 0) {
                throw ApiErrorException::translated(422, 'manufacturing.production_order_cost_overflow', 'manufacturing.production_order_cost_overflow');
            }
        }

        $order->forceFill(['material_cost' => $materialCost])->save();

        return $movements;
    }

    /**
     * Pengeluaran komponen ke subkontraktor (T6B-PR5, #1343): movement keluar `subcontract_issue`.
     *
     * Kuantitas divalidasi terhadap saldo berjalan (422 `stock.insufficient`) sebelum movement ditulis.
     * `unit_cost` gudang berskala 2, jadi biaya 4 desimal dibulatkan half-up via BCMath. Bin opsional
     * hanya disimpan sebagai atribut movement; alokasi bin FIFO/FEFO tidak tersedia di build ini.
     *
     * @param  array<int, array{issue_id: int, product_id: int, warehouse_id: int, warehouse_bin_id?: int|null, quantity: string, unit_cost?: string|null, notes?: string|null}>  $components
     * @return array<int, StockMovement>
     */
    public function postSubcontractComponentIssue(SubcontractOrder $order, string $issueDate, array $components): array
    {
        $movedAt = Carbon::parse($issueDate)->startOfDay();
        $this->assertFiscalYearOpen($movedAt);

        $outflows = array_map(
            static fn (array $component): array => [
                (int) $component['product_id'],
                (int) $component['warehouse_id'],
                (string) $component['quantity'],
            ],
            $components,
        );

        $this->assertNoNegativeStock($outflows);

        $scopes = [];
        $movements = [];

        foreach ($components as $component) {
            $productId = (int) $component['product_id'];
            $warehouseId = (int) $component['warehouse_id'];
            $unitCost = BcMath::round($this->decimalString($component['unit_cost'] ?? '0'), 2);

            $movement = $this->record([
                'movement_type' => self::SUBCONTRACT_ISSUE,
                'reference_type' => SubcontractOrder::class,
                'reference_id' => $order->id,
                'reference_number' => $order->order_number,
                'source_line_id' => (int) $component['issue_id'],
                'warehouse_id' => $warehouseId,
                'warehouse_bin_id' => $component['warehouse_bin_id'] ?? null,
                'product_id' => $productId,
                'quantity_in' => 0,
                'quantity_out' => $this->decimalString($component['quantity']),
                'unit_cost' => $unitCost,
                'notes' => $component['notes'] ?? $order->notes,
                'moved_at' => $movedAt,
                'created_by' => Auth::id(),
            ]);

            $scopes[] = [$productId, $warehouseId];
            $movements[] = $movement;
        }

        $this->rebuildBalances($scopes);
        $this->assertNoNegativeStockFrom($outflows, $movedAt);

        return $movements;
    }

    /**
     * Output barang jadi (T4B-PR3b, #1094): movement masuk `production_output` ke gudang tujuan pada
     * biaya aktual = (biaya material + overhead) / kuantitas jadi (BCMath). Kolom unit_cost stok berskala 2,
     * jadi biaya ledger = pembulatan biaya aktual; selisih pembulatan menjadi varians di jurnal penyelesaian.
     *
     * Produk ber-lot/serial memakai alokasi dokumen `production_orders` dari $inboundLotData
     * (`lot_number`, `expiry_date`, `serial_numbers`); tanpa data itu pencatatan lot ditolak 422.
     *
     * @param  array{lot_number?: string|null, expiry_date?: string|null, serial_numbers?: list<string>}|null  $inboundLotData
     */
    public function postProductionOutput(
        ProductionOrder $order,
        string $completionDate,
        string $qtyCompleted,
        string $qtyScrapped = '0.0000',
        string $overheadCost = '0.00',
        ?array $inboundLotData = null,
    ): StockMovement {
        $qtyCompleted = BcMath::round($qtyCompleted, 2);

        if (bccomp($qtyCompleted, '0', 2) <= 0 || bccomp($qtyScrapped, '0', 4) < 0 || bccomp($overheadCost, '0', 2) < 0) {
            throw ApiErrorException::translated(422, 'manufacturing.production_order_invalid_output', 'manufacturing.production_order_invalid_output');
        }

        if ($order->target_warehouse_id === null) {
            throw ApiErrorException::translated(422, 'manufacturing.production_order_no_target_warehouse', 'manufacturing.production_order_no_target_warehouse');
        }

        $this->assertProductionWarehouseOwned($order, (int) $order->target_warehouse_id);

        $order->loadMissing('product');

        $movedAt = Carbon::parse($completionDate)->startOfDay();
        $this->assertFiscalYearOpen($movedAt);

        $totalCost = bcadd((string) $order->material_cost, $overheadCost, 4);
        $actualUnitCost = bcdiv($totalCost, $qtyCompleted, 4);
        $unitCost = BcMath::round($actualUnitCost, 2);

        // Fail-closed: nilai di atas kapasitas decimal(15,2) ditolak 422 sebelum ada baris yang ditulis.
        $finishedValue = BcMath::round(bcmul($qtyCompleted, $unitCost, 6), 2);

        if (bccomp($totalCost, self::MAX_DECIMAL_15_2, 2) > 0
            || bccomp($unitCost, self::MAX_DECIMAL_15_2, 2) > 0
            || bccomp($finishedValue, self::MAX_DECIMAL_15_2, 2) > 0) {
            throw ApiErrorException::translated(422, 'manufacturing.production_order_cost_overflow', 'manufacturing.production_order_cost_overflow');
        }

        $movement = $this->record([
            'movement_type' => 'production_output',
            'reference_type' => ProductionOrder::class,
            'reference_id' => $order->id,
            'reference_number' => $order->order_number,
            'source_line_id' => null,
            'warehouse_id' => (int) $order->target_warehouse_id,
            'product_id' => (int) $order->product_id,
            'quantity_in' => $qtyCompleted,
            'quantity_out' => 0,
            'unit_cost' => $unitCost,
            'notes' => $order->notes,
            'moved_at' => $movedAt,
            'created_by' => Auth::id(),
        ], $order->product);

        $this->recordInboundProductionLots($order, $qtyCompleted, $inboundLotData);
        $this->allocateLots($movement, 'inbound', 'production_orders', (int) $order->id);

        $this->rebuildBalances([[(int) $order->product_id, (int) $order->target_warehouse_id]]);

        return $movement->refresh();
    }

    /**
     * Output multi-produk (co-product/by-product, T9B-PR3 #1683): satu movement masuk `production_output`
     * per baris output ber-`actual_good_qty` > 0 dengan `source_line_id = production_order_outputs.id`
     * sehingga beberapa output pada satu order tidak saling menimpa. Produk ber-lot/serial memakai
     * alokasi dokumen `production_order_outputs` per baris output (`lot_code` -> lot_number).
     *
     * @param  iterable<int, ProductionOrderOutput>  $outputs
     * @return list<StockMovement>
     */
    public function postProductionOutputs(
        ProductionOrder $order,
        string $completionDate,
        iterable $outputs,
        ?string $expiryDate = null,
    ): array {
        if ($order->target_warehouse_id === null) {
            throw ApiErrorException::translated(422, 'manufacturing.production_order_no_target_warehouse', 'manufacturing.production_order_no_target_warehouse');
        }

        $this->assertProductionWarehouseOwned($order, (int) $order->target_warehouse_id);

        $movedAt = Carbon::parse($completionDate)->startOfDay();
        $this->assertFiscalYearOpen($movedAt);

        $scopes = [];
        $movements = [];

        foreach ($outputs as $output) {
            $quantity = BcMath::round((string) $output->actual_good_qty, 2);

            if (bccomp($quantity, '0', 2) <= 0) {
                continue;
            }

            $unitCost = BcMath::round((string) $output->allocated_unit_cost, 2);
            $finishedValue = BcMath::round(bcmul($quantity, $unitCost, 6), 2);

            if (bccomp($unitCost, self::MAX_DECIMAL_15_2, 2) > 0
                || bccomp($finishedValue, self::MAX_DECIMAL_15_2, 2) > 0) {
                throw ApiErrorException::translated(422, 'manufacturing.production_order_cost_overflow', 'manufacturing.production_order_cost_overflow');
            }

            $product = $output->product ?? Product::query()->findOrFail((int) $output->product_id);

            $movement = $this->record([
                'movement_type' => 'production_output',
                'reference_type' => ProductionOrder::class,
                'reference_id' => $order->id,
                'reference_number' => $order->order_number,
                'source_line_id' => (int) $output->id,
                'warehouse_id' => (int) $order->target_warehouse_id,
                'product_id' => (int) $output->product_id,
                'quantity_in' => $quantity,
                'quantity_out' => 0,
                'unit_cost' => $unitCost,
                'notes' => $order->notes,
                'moved_at' => $movedAt,
                'created_by' => Auth::id(),
            ], $product);

            $this->recordInboundOutputLots($output, $product, $quantity, $expiryDate);
            $this->allocateLots($movement, 'inbound', 'production_order_outputs', (int) $output->id);

            $scopes[] = [(int) $output->product_id, (int) $order->target_warehouse_id];
            $movements[] = $movement;
        }

        if ($scopes !== []) {
            $this->rebuildBalances($scopes);
        }

        return array_map(static fn (StockMovement $movement): StockMovement => $movement->refresh(), $movements);
    }

    /**
     * Membalik seluruh movement produksi order (T4B-PR3b, #1094): output (bila ada) dibalik lebih dulu,
     * lalu konsumsi material. Lot ikut dibalik lewat reverseLots; saldo dihitung ulang dan ditolak 422
     * bila ada saldo berjalan yang memburuk menjadi negatif. Idempoten per movement asal.
     *
     * @return list<StockMovement>
     */
    public function reverseProductionOrder(ProductionOrder $order, string $reversalDate): array
    {
        $movedAt = Carbon::parse($reversalDate)->startOfDay();
        $this->assertFiscalYearOpen($movedAt);

        return TransactionRetrier::run(function () use ($order, $movedAt): array {
            $snapshot = $this->balanceSnapshot(ProductionOrder::class, (int) $order->id);

            $originals = StockMovement::query()
                ->where('reference_type', ProductionOrder::class)
                ->where('reference_id', $order->id)
                ->whereIn('movement_type', ['production_output', 'production_consume'])
                ->with('product')
                ->orderByRaw("CASE movement_type WHEN 'production_output' THEN 0 ELSE 1 END")
                ->orderBy('id')
                ->get();

            $reversals = [];
            $scopes = [];

            // Kunci saldo FG (lockForUpdate) dan tolak 422 SEBELUM pembalik output ditulis, agar penjualan
            // FG konkuren tidak pernah mendorong stok menjadi negatif.
            $outputOutflows = [];

            foreach ($originals as $original) {
                if ($original->movement_type === 'production_output' && ! $this->productionMovementReversed($order, $original)) {
                    $outputOutflows[] = [(int) $original->product_id, (int) $original->warehouse_id, bcadd((string) $original->quantity_in, '0', 2)];
                }
            }

            $this->assertNoNegativeStock($outputOutflows);

            foreach ($originals as $original) {
                $reversalType = $original->movement_type . '_reversal';

                if ($this->productionMovementReversed($order, $original)) {
                    continue;
                }

                $reversal = $this->record([
                    'movement_type' => $reversalType,
                    'reference_type' => ProductionOrder::class,
                    'reference_id' => $order->id,
                    'reference_number' => $original->reference_number,
                    'source_line_id' => $original->source_line_id,
                    'warehouse_id' => $original->warehouse_id,
                    'product_id' => $original->product_id,
                    'quantity_in' => $original->quantity_out,
                    'quantity_out' => $original->quantity_in,
                    'unit_cost' => $original->unit_cost,
                    'notes' => 'Pembalik perintah produksi',
                    'moved_at' => $movedAt,
                    'created_by' => Auth::id(),
                ], $original->product);

                $this->reverseLots($original, $reversal);

                $scopes[] = [(int) $original->product_id, (int) $original->warehouse_id, $movedAt];
                $reversals[] = $reversal;
            }

            $this->recalculateFromMovedAt($scopes, enforceOpenPeriod: false, baseline: $snapshot);

            return $reversals;
        });
    }

    /**
     * Landed cost terposting (T2B-PR7, #1015): satu movement `landed_cost_adjustment` per alokasi
     * yang porsi persediaannya > 0. Tanpa perubahan kuantitas; hanya rata-rata biaya yang bergerak.
     * Tidak memanggil AllocateStockLotsService karena kuantitas fisik tidak berubah.
     */
    public function postLandedCost(LandedCost $landedCost): void
    {
        $landedCost->loadMissing('allocations');
        $scopes = [];
        $costStart = $landedCost->cost_date->copy()->startOfDay();

        foreach ($landedCost->allocations as $allocation) {
            if (bccomp((string) $allocation->inventory_amount, '0', 2) <= 0) {
                continue;
            }

            // Kronologis: adjustment tidak boleh mendahului movement terakhir di scope (GR/DO), agar
            // tidak mengubah unit_cost DO historis atau mendahului penerimaan (cost_date < receipt_date).
            $latestMovedAt = StockMovement::query()
                ->where('product_id', (int) $allocation->product_id)
                ->where('warehouse_id', (int) $allocation->warehouse_id)
                ->max('moved_at');
            $latestMovedAt = $latestMovedAt !== null ? Carbon::parse($latestMovedAt) : null;
            $movedAt = $latestMovedAt !== null && $latestMovedAt->gt($costStart)
                ? $latestMovedAt->copy()
                : $costStart;

            $this->record([
                'movement_type' => 'landed_cost_adjustment',
                'reference_type' => LandedCost::class,
                'reference_id' => $landedCost->id,
                'reference_number' => $landedCost->landed_cost_number,
                'source_line_id' => (int) $allocation->id,
                'warehouse_id' => (int) $allocation->warehouse_id,
                'product_id' => (int) $allocation->product_id,
                'quantity_in' => 0,
                'quantity_out' => 0,
                'unit_cost' => $allocation->inventory_amount,
                'notes' => $landedCost->notes,
                'moved_at' => $movedAt,
                'created_by' => $landedCost->posted_by ?? Auth::id(),
            ]);

            $scopes[] = [(int) $allocation->product_id, (int) $allocation->warehouse_id];
        }

        if ($scopes !== []) {
            $this->rebuildBalances($scopes);
        }
    }

    /**
     * Pembatalan landed cost: movement pembalik `landed_cost_reversal` per alokasi yang sama, sehingga
     * rata-rata biaya kembali ke nilai sebelum posting. Idempoten per alokasi.
     */
    public function reverseLandedCost(LandedCost $landedCost): void
    {
        $this->assertFiscalYearOpen(now());
        $this->assertPeriodOpenForMovement(now());

        $originals = StockMovement::query()
            ->where('movement_type', 'landed_cost_adjustment')
            ->where('reference_type', LandedCost::class)
            ->where('reference_id', $landedCost->id)
            ->get();

        $scopes = [];

        foreach ($originals as $original) {
            $alreadyReversed = StockMovement::query()
                ->where('movement_type', 'landed_cost_reversal')
                ->where('reference_type', LandedCost::class)
                ->where('reference_id', $landedCost->id)
                ->where('source_line_id', $original->source_line_id)
                ->exists();

            if ($alreadyReversed) {
                continue;
            }

            $this->record([
                'movement_type' => 'landed_cost_reversal',
                'reference_type' => LandedCost::class,
                'reference_id' => $landedCost->id,
                'reference_number' => $original->reference_number,
                'source_line_id' => $original->source_line_id,
                'warehouse_id' => $original->warehouse_id,
                'product_id' => $original->product_id,
                'quantity_in' => 0,
                'quantity_out' => 0,
                'unit_cost' => $original->unit_cost,
                'notes' => 'Pembalik landed cost dibatalkan',
                'moved_at' => now(),
                'created_by' => Auth::id(),
            ]);

            $scopes[] = [(int) $original->product_id, (int) $original->warehouse_id];
        }

        if ($scopes !== []) {
            $this->rebuildBalances($scopes);
        }
    }

    /**
     * Pembatalan retur terkonfirmasi: movement pembalik `sales_return_reversal` (keluar).
     * Dicek seperti pembatalan DO: periode hari ini, dan saldo tidak boleh jatuh negatif.
     */
    public function reverseSalesReturn(SalesReturn $salesReturn, string $trigger = self::TRIGGER_CANCEL): void
    {
        $this->assertFiscalYearOpen(now());
        $this->assertPeriodOpenForMovement(now());

        $this->reverseDocument(
            referenceType: SalesReturn::class,
            referenceId: $salesReturn->id,
            reversalType: 'sales_return',
            createdBy: Auth::id(),
            trigger: $trigger,
        );

        $reversals = StockMovement::query()
            ->where('reference_type', SalesReturn::class)
            ->where('reference_id', $salesReturn->id)
            ->where('movement_type', 'sales_return_reversal')
            ->get();

        $outflows = [];

        foreach ($reversals as $movement) {
            $outflows[] = [(int) $movement->product_id, (int) $movement->warehouse_id, $this->decimalString((string) $movement->quantity_out)];
        }

        // Pakai moved_at movement pembalik yang baru dibuat (bukan now() kedua) agar tidak ada clock-skew
        // antara tanggal pembalik yang diperiksa dan tanggal yang tercatat di movement.
        $movedAt = $reversals->min('moved_at');

        if ($movedAt === null) {
            return;
        }

        $this->assertNoNegativeStockFrom($outflows, Carbon::parse($movedAt));
    }

    /**
     * @return Collection<int, DeliveryOrderItem>
     */
    public function reverseDeliveryOrder(DeliveryOrder $deliveryOrder, string $trigger = self::TRIGGER_CANCEL): Collection
    {
        $deliveryOrder->loadMissing('items');

        // Batal memakai tanggal hari ini: periode & tahun fiskal DARI TANGGAL PEMBALIK (bukan
        // fiscal_year_id DO), agar pembatalan lintas tahun fiskal tidak salah kunci (422 bila terkunci).
        $this->assertFiscalYearOpen(now());
        $this->assertPeriodOpenForMovement(now());

        $this->reverseDocument(
            referenceType: DeliveryOrder::class,
            referenceId: $deliveryOrder->id,
            reversalType: 'sales',
            createdBy: Auth::id(),
            trigger: $trigger,
        );

        return $deliveryOrder->items;
    }

    /**
     * Membalik semua movement dokumen yang sudah terposting dengan movement
     * pembalik. Histori tidak dihapus (Issue #356, baris 3-4).
     *
     * Pembalik dibuat per movement asal dan bersifat idempoten: jika pembalik
     * untuk movement asal sudah ada, tidak dibuat lagi.
     */
    public function reverseDocument(
        string $referenceType,
        int $referenceId,
        string $reversalType,
        ?int $createdBy = null,
        string $trigger = self::TRIGGER_CANCEL,
    ): void {
        // Atomik: bila saldo ditolak (422), pembalik yang sudah ditulis ikut dibatalkan.
        TransactionRetrier::run(function () use (
            $referenceType,
            $referenceId,
            $reversalType,
            $createdBy,
            $trigger,
        ): void {
            $snapshot = $this->balanceSnapshot($referenceType, $referenceId);
            $scopes = $this->appendReversals($referenceType, $referenceId, $reversalType, $createdBy, $trigger);

            // Batal memakai tanggal pembatalan (hari ini). Periode tertutup ditolak oleh
            // jurnal pembalik (#357, error entry_date), bukan guard stok, agar kontrak
            // batal yang sudah ada tetap.
            $this->recalculateFromMovedAt($scopes, enforceOpenPeriod: false, baseline: $snapshot);
            $this->assertDocumentBinsNotNegative($referenceType, $referenceId);
        });
    }

    /**
     * Edit dokumen terposting (Issue #372): pembalik bertanggal movement asli,
     * lalu $repost memposting ulang item baru, lalu saldo dihitung ulang dan
     * ditolak (422) bila ada saldo berjalan negatif. Semua dalam satu transaksi.
     *
     * @param  callable(): void  $repost
     */
    public function editDocument(
        string $referenceType,
        int $referenceId,
        string $reversalType,
        callable $repost,
        ?int $createdBy = null,
    ): void {
        DB::transaction(function () use ($referenceType, $referenceId, $reversalType, $repost, $createdBy): void {
            $snapshot = $this->balanceSnapshot($referenceType, $referenceId);
            $scopes = $this->appendReversals(
                $referenceType,
                $referenceId,
                $reversalType,
                $createdBy,
                self::TRIGGER_EDIT,
            );

            $repost();

            $this->recalculateFromMovedAt($scopes, baseline: $snapshot);
            $this->assertDocumentBinsNotNegative($referenceType, $referenceId);
        });
    }

    /**
     * Menolak pengeluaran yang membuat stok negatif (Issue #356, baris 6).
     *
     * Dipanggil di dalam transaksi. Baris saldo diambil dengan lockForUpdate
     * agar dua dokumen keluar bersamaan tidak sama-sama lolos. Akumulasi dan
     * perbandingan memakai BCMath (tanpa float) dan scope dikunci berurutan
     * (ksort) agar tidak terjadi deadlock antar transaksi.
     *
     * @param  array<int, array{0:int,1:int,2:float|string}>  $outflows  [product_id, warehouse_id, quantity]
     */
    public function assertNoNegativeStock(array $outflows): void
    {
        $required = [];

        foreach ($outflows as [$productId, $warehouseId, $quantity]) {
            $quantity = $this->decimalString($quantity);

            if (bccomp($quantity, '0', 4) <= 0) {
                continue;
            }

            $key = $productId . ':' . $warehouseId;
            $required[$key] = bcadd($required[$key] ?? '0', $quantity, 4);
        }

        uksort($required, static function (string $a, string $b): int {
            [$productA, $warehouseA] = array_map('intval', explode(':', $a));
            [$productB, $warehouseB] = array_map('intval', explode(':', $b));

            return [$productA, $warehouseA] <=> [$productB, $warehouseB];
        });

        foreach ($required as $key => $quantity) {
            [$productId, $warehouseId] = array_map('intval', explode(':', $key));

            $available = bcadd((string) (StockMovement::query()
                ->where('product_id', $productId)
                ->where('warehouse_id', $warehouseId)
                ->lockForUpdate()
                ->orderByDesc('moved_at')
                ->orderByDesc('id')
                ->value('balance_after') ?? '0'), '0', 4);

            if (bccomp($available, $quantity, 4) < 0) {
                // Issue #360 baris 5: pesan memakai nama, bukan id mentah (i18n en/id).
                $productName = Product::query()->whereKey($productId)->value('name');
                $warehouseName = Warehouse::query()->whereKey($warehouseId)->value('name');

                throw ValidationException::withMessages([
                    'items' => [__('stock.insufficient', [
                        'product' => $productName ?? '#' . $productId,
                        'warehouse' => $warehouseName ?? '#' . $warehouseId,
                        'available' => $available,
                        'required' => $quantity,
                    ])],
                ])->status(422);
            }
        }
    }

    /**
     * Review #444 butir 2: pengeluaran bertanggal $from. Setiap scope (product+warehouse)
     * pengeluaran diperiksa saldo berjalannya sejak $from, bukan hanya saldo akhir.
     *
     * @param  array<int, array{0:int,1:int,2:float|string}>  $outflows  [product_id, warehouse_id, quantity]
     */
    public function assertNoNegativeStockFrom(array $outflows, CarbonInterface $from): void
    {
        foreach ($outflows as [$productId, $warehouseId, $quantity]) {
            if (bccomp($this->decimalString($quantity), '0', 4) > 0) {
                $this->assertNoNegativeRunningBalanceFrom((int) $productId, (int) $warehouseId, $from);
            }
        }
    }

    /**
     * Membalik movement transfer: dispatch (transfer_out) dan receive (transfer_in).
     * Dipisah agar tipe pembalik mengikuti tipe asal.
     */
    public function reverseTransfer(StockTransfer $stockTransfer): void
    {
        // Issue #372: batal memakai tanggal pembatalan (hari ini); periode tertutup 422.
        $this->assertFiscalYearOpen(now());

        // Atomik dan urutan tetap: transfer_in (gudang tujuan) dibalik lebih dulu. Bila stok di
        // tujuan sudah terpakai, 422 dari withdrawAfterInbound membatalkan seluruh pembalikan,
        // sehingga serial/lot di gudang asal tidak tertinggal setengah jalan.
        DB::transaction(function () use ($stockTransfer): void {
            $this->reverseMovementsOfType(
                StockTransfer::class,
                $stockTransfer->id,
                'transfer_in',
                'transfer_in_reversal',
            );
            $this->reverseMovementsOfType(
                StockTransfer::class,
                $stockTransfer->id,
                'transfer_out',
                'transfer_out_reversal',
            );
        });
    }

    /**
     * Post a stock movement originating from an offline RF WMS scan (Track 7C PR2, #1587).
     *
     * The caller supplies server-derived quantities and valuation attributes; unit cost/COGS
     * from the client payload is never accepted. `record()` keeps the period guard and
     * idempotent reference upsert semantics used by all other documents.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function postWmsOfflineMovement(array $attributes, ?Product $product = null): StockMovement
    {
        return $this->record($attributes, $product);
    }

    /**
     * Validasi `returned_lot_allocations` terhadap StockMovementLot `sales` asli (dikurangi lot/serial
     * yang sudah pernah diretur) lalu simpan sebagai DocumentLotAllocation `pos_refund_items` agar
     * nomor lot/serial yang benar-benar dikembalikan pelanggan yang dipulihkan.
     */
    private function persistPosRefundLotAllocations(
        PosRefund $refund,
        PosRefundItem $refundItem,
        PosOrderItem $orderItem,
        string $quantity,
    ): void {
        $product = $orderItem->product;

        if (! $product->requiresTracking()) {
            return;
        }

        $rows = $refundItem->returned_lot_allocations;

        if (! is_array($rows) || $rows === []) {
            return;
        }

        $salesMovement = StockMovement::query()
            ->where('reference_type', PosOrder::class)
            ->where('reference_id', $orderItem->pos_order_id)
            ->where('movement_type', 'sales')
            ->where('source_line_id', $orderItem->id)
            ->where('warehouse_id', $refund->warehouse_id)
            ->first();

        if ($salesMovement === null) {
            $this->throwLotAllocationRequired();
        }

        $availableLots = [];
        $availableSerials = [];
        $lotMeta = [];
        $serialMeta = [];

        foreach ($salesMovement->lotAllocations()->with(['lot', 'serial'])->get() as $allocation) {
            $serialNumber = $allocation->serial?->serial_number;
            $lotNumber = $allocation->lot?->lot_number;

            if ($serialNumber !== null) {
                $availableSerials[$serialNumber] = '1.00';
                $serialMeta[$serialNumber] = $allocation;

                continue;
            }

            if ($lotNumber !== null) {
                $availableLots[$lotNumber] = bcadd($availableLots[$lotNumber] ?? '0.00', (string) $allocation->quantity, 2);
                $lotMeta[$lotNumber] = $allocation;
            }
        }

        foreach ($this->previousPosReturnLots($refund, $orderItem) as $previous) {
            $serialNumber = $previous->serial?->serial_number;
            $lotNumber = $previous->lot?->lot_number;

            if ($serialNumber !== null) {
                $availableSerials[$serialNumber] = '0.00';

                continue;
            }

            if ($lotNumber !== null && isset($availableLots[$lotNumber])) {
                $availableLots[$lotNumber] = bcsub($availableLots[$lotNumber], (string) $previous->quantity, 2);
            }
        }

        $prepared = [];
        $total = '0.00';
        $seenSerials = [];

        foreach (array_values($rows) as $row) {
            if (! is_array($row)) {
                $this->throwLotAllocationRequired();
            }

            $rowQuantity = $this->decimalString($row['quantity'] ?? '0');
            $serialNumber = isset($row['serial_number']) && is_string($row['serial_number']) ? trim($row['serial_number']) : null;
            $lotNumber = isset($row['lot_number']) && is_string($row['lot_number']) ? trim($row['lot_number']) : null;

            if (bccomp($rowQuantity, '0', 4) <= 0) {
                $this->throwLotAllocationRequired();
            }

            if ($serialNumber !== null && $serialNumber !== '') {
                if (
                    ! isset($availableSerials[$serialNumber])
                    || bccomp($availableSerials[$serialNumber], '1.00', 2) < 0
                    || in_array($serialNumber, $seenSerials, true)
                    || bccomp($rowQuantity, '1.00', 2) !== 0
                ) {
                    $this->throwLotAllocationRequired();
                }

                $allocation = $serialMeta[$serialNumber];
                $prepared[] = [
                    'product_lot_id' => $allocation->product_lot_id,
                    'product_serial_id' => $allocation->product_serial_id,
                    'lot_number' => $allocation->lot?->lot_number,
                    'expiry_date' => $allocation->lot?->expiry_date,
                    'serial_number' => $serialNumber,
                    'quantity' => '1.00',
                ];
                $seenSerials[] = $serialNumber;
            } elseif ($lotNumber !== null && $lotNumber !== '') {
                if (! isset($availableLots[$lotNumber]) || bccomp($rowQuantity, $availableLots[$lotNumber], 2) > 0) {
                    $this->throwLotAllocationRequired();
                }

                $allocation = $lotMeta[$lotNumber];
                $prepared[] = [
                    'product_lot_id' => $allocation->product_lot_id,
                    'product_serial_id' => null,
                    'lot_number' => $lotNumber,
                    'expiry_date' => $allocation->lot?->expiry_date,
                    'serial_number' => null,
                    'quantity' => $rowQuantity,
                ];
                $availableLots[$lotNumber] = bcsub($availableLots[$lotNumber], $rowQuantity, 2);
            } else {
                $this->throwLotAllocationRequired();
            }

            $total = bcadd($total, $rowQuantity, 2);
        }

        if (bccomp($total, $quantity, 2) !== 0) {
            $this->throwLotAllocationRequired();
        }

        DocumentLotAllocation::query()
            ->where('document_item_type', 'pos_refund_items')
            ->where('document_item_id', (int) $refundItem->id)
            ->delete();

        foreach ($prepared as $row) {
            DocumentLotAllocation::query()->create([
                'document_item_type' => 'pos_refund_items',
                'document_item_id' => (int) $refundItem->id,
                ...$row,
            ]);
        }
    }

    /**
     * Lot/serial yang sudah dipulihkan movement `pos_return` sebelumnya untuk baris pesanan yang sama.
     *
     * @return Collection<int, StockMovementLot>
     */
    private function previousPosReturnLots(PosRefund $refund, PosOrderItem $orderItem): Collection
    {
        $refundIds = PosRefund::query()->where('pos_order_id', $orderItem->pos_order_id)->pluck('id');
        $movementIds = StockMovement::query()
            ->where('movement_type', 'pos_return')
            ->where('source_line_id', $orderItem->id)
            ->where('warehouse_id', $refund->warehouse_id)
            ->where(function ($query) use ($orderItem, $refundIds): void {
                $query->where(function ($inner) use ($orderItem): void {
                    $inner->where('reference_type', PosOrder::class)->where('reference_id', $orderItem->pos_order_id);
                })->orWhere(function ($inner) use ($refundIds): void {
                    $inner->where('reference_type', PosRefund::class)->whereIn('reference_id', $refundIds);
                });
            })
            ->pluck('id');

        if ($movementIds->isEmpty()) {
            return new Collection;
        }

        return StockMovementLot::query()
            ->whereIn('stock_movement_id', $movementIds)
            ->with(['lot', 'serial'])
            ->get();
    }

    private function throwLotAllocationRequired(): never
    {
        throw ApiErrorException::translated(422, 'wms.lot_allocation_required', 'wms_api.lot_allocation_required');
    }

    /**
     * Tanggal movement retur POS: tidak boleh mendahului movement terakhir pada scope produk+gudang
     * maupun tanggal pembukuan efektif jurnal (periode terbuka), agar stok selalu selaras periode GL.
     */
    private function posReturnMovedAt(int $productId, int $warehouseId, CarbonInterface $now, string $effectivePostingDate): Carbon
    {
        $floor = Carbon::parse($now);

        if (Carbon::parse($effectivePostingDate)->startOfDay()->gt($floor)) {
            $floor = Carbon::parse($effectivePostingDate)->startOfDay();
        }

        $latest = StockMovement::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->max('moved_at');
        $latestAt = $latest === null ? null : Carbon::parse($latest);

        return $latestAt !== null && $latestAt->gt($floor) ? $latestAt : $floor;
    }

    /**
     * Rata-rata biaya setelah pembalik output produksi: (saldo x avg - qty x biaya_balik) / (saldo - qty);
     * saldo tersisa <= 0 menghasilkan 0; hasil tidak pernah negatif (pembulatan).
     */
    private function averageAfterOutputReversal(string $positiveBalance, string $averageCost, string $quantityOut, string $reversalUnitCost): string
    {
        $remaining = bcsub($positiveBalance, $quantityOut, 2);

        if (bccomp($remaining, '0', 2) <= 0) {
            return '0.00000000';
        }

        $removed = BcMath::round(bcmul($quantityOut, bcadd($reversalUnitCost, '0', 2), 6), 2);
        $pool = bcsub(bcmul($positiveBalance, $averageCost, 8), $removed, 8);

        return bccomp($pool, '0', 8) < 0 ? '0.00000000' : bcdiv($pool, $remaining, 8);
    }

    private function persistBalanceChain(StockMovement $movement, string $balance, string $averageCost): void
    {
        $averageCostRounded = BcMath::round($averageCost, 2);

        if (bccomp((string) ($movement->balance_after ?? '0'), $balance, 2) !== 0
            || $movement->average_cost_after === null
            || bccomp((string) $movement->average_cost_after, $averageCostRounded, 2) !== 0
            || $movement->isDirty('unit_cost')) {
            $movement->forceFill([
                'balance_after' => $balance,
                'average_cost_after' => $averageCostRounded,
            ])->saveQuietly();
        }
    }

    private function decimalString(float|string $value): string
    {
        if (is_string($value)) {
            $value = trim($value);

            if ($value === '') {
                return '0';
            }

            // Desimal eksak dilewatkan apa adanya; normalisasi notasi ilmiah agar BCMath (PHP 8.4)
            // tidak menerima '1.0E-5' lalu melempar ValueError.
            if (preg_match('/^[+-]?\d+(?:\.\d+)?$/', $value) === 1) {
                return $value;
            }

            return is_numeric($value) ? sprintf('%.8F', (float) $value) : '0';
        }

        return sprintf('%.4F', $value);
    }

    private function productionMovementReversed(ProductionOrder $order, StockMovement $original): bool
    {
        return StockMovement::query()
            ->where('movement_type', $original->movement_type . '_reversal')
            ->where('reference_type', ProductionOrder::class)
            ->where('reference_id', $order->id)
            ->where('source_line_id', $original->source_line_id)
            ->where('warehouse_id', $original->warehouse_id)
            ->where('product_id', $original->product_id)
            ->exists();
    }

    /**
     * Gudang sumber/tujuan harus milik cabang dan perusahaan order (fail-closed 422).
     */
    private function assertProductionWarehouseOwned(ProductionOrder $order, int $warehouseId): void
    {
        $warehouse = Warehouse::query()->find($warehouseId, ['id', 'branch_id', 'company_id']);
        $owned = $warehouse !== null;

        if ($owned && $order->branch_id !== null) {
            $owned = $warehouse->branch_id !== null && (int) $warehouse->branch_id === (int) $order->branch_id;
        }

        if ($owned && $order->company_id !== null) {
            $owned = StockMovement::companyIdFromWarehouse($warehouseId) === (int) $order->company_id;
        }

        if (! $owned) {
            throw ApiErrorException::translated(422, 'manufacturing.production_order_warehouse_mismatch', 'manufacturing.production_order_warehouse_mismatch');
        }
    }

    /**
     * Baris konsumsi yang akan diposting: kuantitas dibulatkan ke skala stok (2), baris nol dilewati
     * (kuantitas terpakai dinolkan), gudang baris jatuh ke gudang sumber order.
     *
     * @param  array<int, string>|null  $itemQuantities
     * @return list<array{item: ProductionOrderItem, warehouse_id: int, quantity: string}>
     */
    private function productionConsumeLines(ProductionOrder $order, ?array $itemQuantities): array
    {
        $lines = [];

        foreach ($order->items as $item) {
            $warehouseId = $item->warehouse_id ?? $order->source_warehouse_id;

            if ($warehouseId === null) {
                throw ApiErrorException::translated(422, 'manufacturing.production_order_no_source_warehouse', 'manufacturing.production_order_no_source_warehouse');
            }

            $quantity = BcMath::round((string) ($itemQuantities[$item->id] ?? $item->quantity_planned), 2);

            if (bccomp($quantity, '0', 2) <= 0) {
                $item->forceFill(['quantity_used' => '0', 'unit_cost' => '0', 'cost' => '0'])->save();

                continue;
            }

            $lines[] = ['item' => $item, 'warehouse_id' => (int) $warehouseId, 'quantity' => $quantity];
        }

        if ($lines === []) {
            throw ApiErrorException::translated(422, 'manufacturing.production_order_nothing_to_consume', 'manufacturing.production_order_nothing_to_consume');
        }

        return $lines;
    }

    /**
     * Lot yang dipilih manual pada baris material dijadikan alokasi dokumen `production_order_items`
     * (hanya untuk produk ber-lot) agar jalur picking mengikuti lot tersebut, bukan FIFO/FEFO.
     */
    private function recordManualProductionLot(ProductionOrderItem $item, string $quantity): void
    {
        DocumentLotAllocation::query()
            ->where('document_item_type', 'production_order_items')
            ->where('document_item_id', $item->id)
            ->delete();

        if ($item->product_lot_id === null || ! $item->product->usesLotTracking()) {
            return;
        }

        DocumentLotAllocation::query()->create([
            'document_item_type' => 'production_order_items',
            'document_item_id' => $item->id,
            'product_lot_id' => $item->product_lot_id,
            'quantity' => $quantity,
        ]);
    }

    /**
     * Alokasi lot masuk untuk satu baris output multi-produk (`production_order_outputs`) berdasarkan
     * `lot_code` baris output. Produk tanpa tracking dilewati; lot-tracked tanpa `lot_code` dibiarkan
     * kosong agar AllocateStockLotsService menolak 422 lot_allocation_required (fail-closed).
     */
    private function recordInboundOutputLots(
        ProductionOrderOutput $output,
        Product $product,
        string $quantity,
        ?string $expiryDate,
    ): void {
        DocumentLotAllocation::query()
            ->where('document_item_type', 'production_order_outputs')
            ->where('document_item_id', $output->id)
            ->delete();

        if (! $product->requiresTracking() || $product->usesSerialTracking()) {
            return;
        }

        $lotNumber = $output->lot_code;

        if ($lotNumber === null || $lotNumber === '') {
            return;
        }

        DocumentLotAllocation::query()->create([
            'document_item_type' => 'production_order_outputs',
            'document_item_id' => $output->id,
            'lot_number' => $lotNumber,
            'expiry_date' => $expiryDate,
            'quantity' => $quantity,
        ]);
    }

    /**
     * @param  array{lot_number?: string|null, expiry_date?: string|null, serial_numbers?: list<string>}|null  $inboundLotData
     */
    private function recordInboundProductionLots(ProductionOrder $order, string $quantity, ?array $inboundLotData): void
    {
        DocumentLotAllocation::query()
            ->where('document_item_type', 'production_orders')
            ->where('document_item_id', $order->id)
            ->delete();

        if (! $order->product->requiresTracking() || $inboundLotData === null) {
            return;
        }

        $lotNumber = $inboundLotData['lot_number'] ?? null;
        $expiryDate = $inboundLotData['expiry_date'] ?? null;

        if ($order->product->usesSerialTracking()) {
            foreach ($inboundLotData['serial_numbers'] ?? [] as $serialNumber) {
                DocumentLotAllocation::query()->create([
                    'document_item_type' => 'production_orders',
                    'document_item_id' => $order->id,
                    'lot_number' => $lotNumber,
                    'expiry_date' => $expiryDate,
                    'serial_number' => $serialNumber,
                    'quantity' => '1',
                ]);
            }

            return;
        }

        if ($lotNumber === null) {
            return;
        }

        DocumentLotAllocation::query()->create([
            'document_item_type' => 'production_orders',
            'document_item_id' => $order->id,
            'lot_number' => $lotNumber,
            'expiry_date' => $expiryDate,
            'quantity' => $quantity,
        ]);
    }

    /**
     * Biaya retur: HPP baris DO asal (sumber kebenaran harga pokok penjualan), atau moving average
     * produk+gudang tujuan bila baris tanpa DO. Tidak pernah negatif.
     */
    private function salesReturnUnitCost(SalesReturn $salesReturn, SalesReturnItem $item): float
    {
        $deliveryUnitCost = $item->deliveryOrderItem?->unit_cost;

        if ($deliveryUnitCost !== null && (float) $deliveryUnitCost > 0) {
            return round((float) $deliveryUnitCost, 2);
        }

        $average = StockMovement::query()
            ->where('product_id', (int) $item->product_id)
            ->where('warehouse_id', (int) $salesReturn->warehouse_id)
            ->where('moved_at', '<=', $salesReturn->return_date->copy()->endOfDay())
            ->orderByDesc('moved_at')
            ->orderByDesc('id')
            ->value('average_cost_after');

        return round(max((float) ($average ?? 0), 0), 2);
    }

    /**
     * Biaya kirim satu baris transfer (Issue #495). Sumber utama: unit_cost movement
     * transfer_out baris yang sama. Fallback data lama tanpa dispatch: avg gudang asal
     * pada movement terakhir hingga tanggal transfer, bukan item.unit_cost.
     */
    private function transferShipmentUnitCost(StockTransfer $stockTransfer, object $item): float
    {
        $dispatchCost = StockMovement::query()
            ->where('reference_type', StockTransfer::class)
            ->where('reference_id', $stockTransfer->id)
            ->where('movement_type', 'transfer_out')
            ->where('source_line_id', (int) $item->id)
            ->value('unit_cost');

        if ($dispatchCost !== null) {
            return (float) $dispatchCost;
        }

        $sourceAverage = StockMovement::query()
            ->where('product_id', (int) $item->product_id)
            ->where('warehouse_id', (int) $stockTransfer->from_warehouse_id)
            ->where('moved_at', '<=', $stockTransfer->transfer_date->copy()->endOfDay())
            ->orderByDesc('moved_at')
            ->orderByDesc('id')
            ->value('average_cost_after');

        return (float) ($sourceAverage ?? 0);
    }

    /**
     * Membuat pembalik per movement asal yang belum dibalik. Mengembalikan scope
     * yang terdampak beserta tanggal pembalik.
     *
     * @return array<int, array{0:int,1:int,2:CarbonInterface}>
     */
    private function appendReversals(
        string $referenceType,
        int $referenceId,
        string $reversalType,
        ?int $createdBy,
        string $trigger,
    ): array {
        $originals = StockMovement::query()
            ->where('reference_type', $referenceType)
            ->where('reference_id', $referenceId)
            ->whereNotIn('movement_type', [
                'goods_receipt_reversal',
                'supplier_return_reversal',
                'adjustment_reversal',
                'transfer_out_reversal',
                'transfer_in_reversal',
                'sales_reversal',
                'sales_return_reversal',
                'production_consume_reversal',
                'production_output_reversal',
            ])
            ->with('product')
            ->get();

        $scopes = [];

        foreach ($originals as $original) {
            $alreadyReversed = StockMovement::query()
                ->where('movement_type', $reversalType . '_reversal')
                ->where('reference_type', $referenceType)
                ->where('reference_id', $referenceId)
                ->where('source_line_id', $original->source_line_id)
                ->where('warehouse_id', $original->warehouse_id)
                ->where('product_id', $original->product_id)
                ->exists();

            if ($alreadyReversed) {
                continue;
            }

            $movedAt = $this->reversalMovedAt($original, $trigger);

            $this->recordReversalMovement(
                $original,
                $referenceType,
                $referenceId,
                $reversalType . '_reversal',
                $movedAt,
                $createdBy ?? Auth::id(),
            );

            $scopes[] = [(int) $original->product_id, (int) $original->warehouse_id, $movedAt];
        }

        return $scopes;
    }

    /**
     * Buat movement pembalik untuk satu movement asli lalu balik alokasi lotnya.
     */
    private function recordReversalMovement(
        StockMovement $original,
        string $referenceType,
        int $referenceId,
        string $reversalType,
        CarbonInterface $movedAt,
        int|string|null $createdBy,
    ): StockMovement {
        $reversal = $this->record([
            'movement_type' => $reversalType,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'reference_number' => $original->reference_number,
            'source_line_id' => $original->source_line_id,
            'warehouse_id' => $original->warehouse_id,
            'warehouse_bin_id' => $original->warehouse_bin_id,
            'product_id' => $original->product_id,
            'quantity_in' => $this->decimalString((string) $original->quantity_out),
            'quantity_out' => $this->decimalString((string) $original->quantity_in),
            'unit_cost' => $original->unit_cost,
            'notes' => 'Pembalik dokumen dibatalkan',
            'moved_at' => $movedAt,
            'created_by' => $createdBy,
        ], $original->product);

        $this->reverseLots($original, $reversal);

        return $reversal;
    }

    /**
     * Saldo bin dokumen (setelah pembalik/repost) tidak boleh negatif. Dipanggil setelah
     * recalculateFromMovedAt agar edit GR (pembalik lalu repost ke bin yang sama) dinilai
     * pada keadaan akhir, bukan keadaan antara.
     */
    private function assertDocumentBinsNotNegative(string $referenceType, int $referenceId): void
    {
        $scopes = StockMovement::query()
            ->where('reference_type', $referenceType)
            ->where('reference_id', $referenceId)
            ->whereNotNull('warehouse_bin_id')
            ->get(['product_id', 'warehouse_id', 'warehouse_bin_id'])
            ->map(static fn (StockMovement $movement): array => [
                (int) $movement->product_id,
                (int) $movement->warehouse_id,
                (int) $movement->warehouse_bin_id,
            ])
            ->unique(static fn (array $scope): string => implode(':', $scope))
            ->values()
            ->all();

        if ($scopes !== []) {
            $this->binAllocator->assertBinsNotNegative($scopes);
        }
    }

    /**
     * Tanggal pembalik (Issue #372): edit memakai moved_at movement asli agar
     * kartu stok historis tetap benar; batal memakai waktu pembatalan.
     */
    private function reversalMovedAt(StockMovement $original, string $trigger): CarbonInterface
    {
        return $trigger === self::TRIGGER_EDIT ? $original->moved_at : now();
    }

    /**
     * Hitung ulang saldo setiap scope terdampak (seluruh rantai ledger scope
     * tersebut, urut moved_at, id), lalu tolak bila ada saldo berjalan yang
     * negatif (422, Issue #372).
     *
     * @param  array<int, array{0:int,1:int,2:CarbonInterface}>  $scopes
     */
    private function recalculateFromMovedAt(array $scopes, bool $enforceOpenPeriod = true, array $baseline = []): void
    {
        if ($scopes === []) {
            return;
        }

        $earliestByScope = [];

        foreach ($scopes as [$productId, $warehouseId, $movedAt]) {
            $key = $productId . ':' . $warehouseId;

            if (! isset($earliestByScope[$key]) || $movedAt->lt($earliestByScope[$key][2])) {
                $earliestByScope[$key] = [$productId, $warehouseId, $movedAt];
            }
        }

        if ($enforceOpenPeriod) {
            foreach ($earliestByScope as [, , $movedAt]) {
                $this->assertFiscalYearOpen($movedAt);
            }
        }

        $scopePairs = array_map(
            static fn (array $scope): array => [$scope[0], $scope[1]],
            array_values($earliestByScope),
        );

        $this->rebuildBalances($scopePairs);

        foreach ($earliestByScope as $key => [$productId, $warehouseId, $movedAt]) {
            $this->assertNoWorsenedNegativeBalance(
                $productId,
                $warehouseId,
                $movedAt,
                $baseline[$key] ?? [],
            );
        }
    }

    /**
     * Saldo per tanggal sebelum operasi, untuk setiap scope (product+warehouse) milik
     * dokumen. Pembanding agar riwayat negatif lama tidak memblokir (review #420).
     *
     * @return array<string, array<string, float>> key "product:warehouse" => [moved_at => saldo]
     */
    private function balanceSnapshot(string $referenceType, int $referenceId): array
    {
        $scopes = StockMovement::query()
            ->where('reference_type', $referenceType)
            ->where('reference_id', $referenceId)
            ->select('product_id', 'warehouse_id')
            ->distinct()
            ->get();

        $snapshot = [];

        foreach ($scopes as $scope) {
            $productId = (int) $scope->product_id;
            $warehouseId = (int) $scope->warehouse_id;

            $snapshot[$productId . ':' . $warehouseId] = $this->closingBalances($productId, $warehouseId);
        }

        return $snapshot;
    }

    /**
     * Saldo akhir pada setiap moved_at (urut waktu). Movement dengan moved_at sama
     * dinilai hasil akhirnya, sehingga pembalik dan repost tidak terbaca sebagai negatif sesaat.
     *
     * @return array<string, float>
     */
    private function closingBalances(int $productId, int $warehouseId): array
    {
        $balances = [];

        $movements = StockMovement::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->orderBy('moved_at')
            ->orderBy('id')
            ->get(['id', 'moved_at', 'balance_after']);

        foreach ($movements as $movement) {
            $balances[$movement->moved_at->format('Y-m-d H:i:s')] = (float) $movement->balance_after;
        }

        return $balances;
    }

    /**
     * Tolak (422) hanya bila pada suatu waktu >= $from saldo menjadi negatif dan lebih
     * rendah daripada saldo pada waktu yang sama sebelum operasi ini (review #420).
     *
     * @param  array<string, float>  $before
     */
    private function assertNoWorsenedNegativeBalance(
        int $productId,
        int $warehouseId,
        CarbonInterface $from,
        array $before,
    ): void {
        $fromKey = $from->format('Y-m-d H:i:s');

        foreach ($this->closingBalances($productId, $warehouseId) as $movedAt => $balance) {
            if ($movedAt < $fromKey || $balance >= 0) {
                continue;
            }

            $balanceBefore = 0.0;

            foreach ($before as $beforeMovedAt => $value) {
                if ($beforeMovedAt > $movedAt) {
                    break;
                }

                $balanceBefore = $value;
            }

            if ($balance >= $balanceBefore) {
                continue;
            }

            $this->throwInsufficientStock(
                $productId,
                $warehouseId,
                StockMovement::query()
                    ->where('product_id', $productId)
                    ->where('warehouse_id', $warehouseId)
                    ->where('moved_at', $movedAt)
                    ->orderByDesc('id')
                    ->first(),
            );
        }
    }

    /**
     * Review #444 butir 2: tolak (422) bila saldo berjalan pada tanggal $from atau sesudahnya
     * negatif. Pembanding dengan riwayat negatif lama mengikuti assertNoWorsenedNegativeBalance.
     */
    private function assertNoNegativeRunningBalanceFrom(int $productId, int $warehouseId, CarbonInterface $from): void
    {
        $fromKey = $from->format('Y-m-d H:i:s');

        foreach ($this->closingBalances($productId, $warehouseId) as $movedAt => $balance) {
            if ($movedAt >= $fromKey && $balance < 0) {
                $this->throwInsufficientStock(
                    $productId,
                    $warehouseId,
                    StockMovement::query()
                        ->where('product_id', $productId)
                        ->where('warehouse_id', $warehouseId)
                        ->where('moved_at', $movedAt)
                        ->orderByDesc('id')
                        ->first(),
                );
            }
        }
    }

    /**
     * Tolak (422) bila tanggal jatuh di tahun fiskal yang tidak terbuka, selaras
     * dengan aturan jurnal (#357). Dipanggil sebelum saldo dihitung ulang.
     */
    private function assertFiscalYearOpen(CarbonInterface $date): void
    {
        $fiscalYear = FiscalYear::query()
            ->where('start_date', '<=', $date->toDateString())
            ->where('end_date', '>=', $date->toDateString())
            ->first();

        if ($fiscalYear !== null && ! $fiscalYear->isOpen()) {
            throw ValidationException::withMessages([
                'items' => [__('stock.period_closed', ['date' => $date->toDateString()])],
            ])->status(422);
        }
    }

    /**
     * Guard penguncian periode (#434): memakai AssertPeriodOpenForPostingAction yang sama
     * dengan jurnal (#423). Tanggal di luar tahun fiskal mana pun tidak dikunci di sini.
     */
    private function assertPeriodOpenForMovement(CarbonInterface $date, ?int $companyId = null): void
    {
        $fiscalYear = FiscalYear::query()
            ->where('start_date', '<=', $date->toDateString())
            ->where('end_date', '>=', $date->toDateString())
            ->first();

        if ($fiscalYear === null) {
            return;
        }

        app(AssertPeriodOpenForPostingAction::class)->execute($fiscalYear->id, $date->toDateString(), $companyId);
    }

    /**
     * Periode surat jalan harus terbuka: tahun fiskal dokumen harus open dan periode tanggal
     * tidak terkunci (AssertPeriodOpenForPostingAction, sama dengan jurnal #423).
     */
    private function assertDeliveryFiscalYearOpen(DeliveryOrder $deliveryOrder, CarbonInterface $date): void
    {
        $fiscalYear = FiscalYear::query()->find($deliveryOrder->fiscal_year_id);

        if ($fiscalYear !== null && ! $fiscalYear->isOpen()) {
            throw ValidationException::withMessages([
                'items' => [__('stock.period_closed', ['date' => $date->toDateString()])],
            ])->status(422);
        }

        app(AssertPeriodOpenForPostingAction::class)->execute(
            (int) $deliveryOrder->fiscal_year_id,
            $date->toDateString(),
            $deliveryOrder->company_id !== null ? (int) $deliveryOrder->company_id : null,
        );
    }

    private function throwInsufficientStock(int $productId, int $warehouseId, ?StockMovement $negative): void
    {
        $productName = Product::query()->whereKey($productId)->value('name');
        $warehouseName = Warehouse::query()->whereKey($warehouseId)->value('name');

        // available = saldo sebelum movement negatif tersebut; required = jumlah keluarnya.
        // Bila movement negatif bukan pengeluaran, required 0 dan available tetap saldo sebelumnya.
        $required = $negative === null ? 0.0 : (float) $negative->quantity_out;
        $available = $negative === null
            ? 0.0
            : (float) $negative->balance_after - (float) $negative->quantity_in + (float) $negative->quantity_out;

        throw ValidationException::withMessages([
            'items' => [__('stock.insufficient', [
                'product' => $productName ?? '#' . $productId,
                'warehouse' => $warehouseName ?? '#' . $warehouseId,
                'available' => $available,
                'required' => $required,
            ])],
        ])->status(422);
    }

    private function reverseMovementsOfType(
        string $referenceType,
        int $referenceId,
        string $originalType,
        string $reversalType,
    ): void {
        $originals = StockMovement::query()
            ->where('reference_type', $referenceType)
            ->where('reference_id', $referenceId)
            ->where('movement_type', $originalType)
            ->with('product')
            ->get();

        $scopes = [];

        foreach ($originals as $original) {
            $alreadyReversed = StockMovement::query()
                ->where('movement_type', $reversalType)
                ->where('reference_type', $referenceType)
                ->where('reference_id', $referenceId)
                ->where('source_line_id', $original->source_line_id)
                ->where('warehouse_id', $original->warehouse_id)
                ->where('product_id', $original->product_id)
                ->exists();

            if ($alreadyReversed) {
                continue;
            }

            $this->recordReversalMovement(
                $original,
                $referenceType,
                $referenceId,
                $reversalType,
                now(),
                Auth::id(),
            );

            $scopes[] = [(int) $original->product_id, (int) $original->warehouse_id];
        }

        if ($scopes !== []) {
            $this->rebuildBalances($scopes);
        }
    }

    /**
     * Hook lot/serial (T2B-PR2, #998). Jalur `inbound` memakai alokasi dokumen; `outbound`
     * memakai alokasi dokumen bila ada, selain itu picking FIFO/FEFO otomatis.
     */
    private function allocateLots(StockMovement $movement, string $direction, string $itemTable, int $itemId): void
    {
        $product = $this->trackedProduct($movement);

        if ($product === null) {
            return;
        }

        if ($direction === 'inbound') {
            $this->lotAllocator->recordInbound($movement, $product, $itemTable, $itemId);

            return;
        }

        $this->lotAllocator->allocateOutbound($movement, $product, $itemTable, $itemId);
    }

    /**
     * Hook pembalik lot/serial (T2B-PR2, #998): membalik alokasi movement asal ke pembalik.
     */
    private function reverseLots(StockMovement $original, StockMovement $reversal): void
    {
        if ($this->trackedProduct($original) !== null) {
            $this->lotAllocator->reverseForMovement($original, $reversal);
        }
    }

    /**
     * Produk ber-tracking (lot/serial) atau null. Produk `none` keluar di sini tanpa menyentuh
     * tabel lot/serial. Relasi `product` di-cache model, jadi tidak ada query berulang.
     */
    private function trackedProduct(StockMovement $movement): ?Product
    {
        $product = $movement->product;

        return $product->requiresTracking() ? $product : null;
    }

    /**
     * Idempotent upsert keyed by reference + type + warehouse + product.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function record(array $attributes, ?Model $product = null): StockMovement
    {
        // T4D-PR2 (#1077): gudang -> cabang gudang -> perusahaan default; tidak pernah null.
        $attributes['company_id'] ??= StockMovement::companyIdFromWarehouse($attributes['warehouse_id'])
            ?? StockMovement::defaultCompanyId();

        $this->assertPeriodOpenForMovement($attributes['moved_at'], $attributes['company_id']);

        $movement = StockMovement::query()->updateOrCreate(
            [
                'movement_type' => $attributes['movement_type'],
                'reference_type' => $attributes['reference_type'],
                'reference_id' => $attributes['reference_id'],
                'source_line_id' => $attributes['source_line_id'],
                'warehouse_id' => $attributes['warehouse_id'],
                'product_id' => $attributes['product_id'],
            ],
            $attributes + ['balance_after' => 0],
        );

        // Produk yang sudah di-load pemanggil (mis. items.product) dipakai ulang agar tidak
        // menambah SELECT products per baris.
        if ($product instanceof Product) {
            $movement->setRelation('product', $product);
        }

        return $movement;
    }
}

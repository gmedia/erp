<?php

namespace App\Services\Wms;

use App\Exceptions\ApiErrorException;
use App\Models\DeliveryOrder;
use App\Models\DocumentLotAllocation;
use App\Models\PosOrder;
use App\Models\PosRefund;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\ProductSerial;
use App\Models\SalesReturnItem;
use App\Models\StockMovement;
use App\Models\StockMovementLot;
use App\Models\StockTransfer;
use App\Models\Warehouse;
use App\Services\StockPostingService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Alokasi lot & serial untuk pergerakan stok (T2B-PR2, #998).
 *
 * Dipanggil dari {@see StockPostingService} setelah movement ditulis.
 * Produk dengan `tracking_mode = none` langsung keluar tanpa query tambahan.
 *
 * Kuantitas memakai bcmath skala 2, selaras kolom decimal(15,2).
 *
 * @phpstan-type LotRow array{lot_number: ?string, expiry_date: ?CarbonInterface, quantity: string, serial_number: ?string, product_lot_id: ?int}
 */
class AllocateStockLotsService
{
    private const SCALE = 2;

    private const ZERO = '0.00';

    private const ONE = '1.00';

    private const TYPE_DELIVERY_ORDER_ITEM = 'delivery_order_items';

    private const MOVEMENT_SALES_RETURN = 'sales_return';

    private const MOVEMENT_POS_RETURN = 'pos_return';

    private const MOVEMENT_TRANSFER_IN = 'transfer_in';

    private const PERMISSION_OVERRIDE_EXPIRED = 'product_lot.override_expired';

    /**
     * Pergerakan masuk: membuat/menambah lot atau mengaktifkan serial sesuai alokasi dokumen.
     */
    public function recordInbound(StockMovement $movement, Product $product, string $documentItemType, int $documentItemId): void
    {
        if (! $product->requiresTracking()) {
            return;
        }

        DB::transaction(function () use ($movement, $product, $documentItemType, $documentItemId): void {
            if ($this->alreadyAllocated($movement)) {
                return;
            }

            $quantity = $this->amount($movement->quantity_in);

            if ($product->usesSerialTracking()) {
                $this->assertIntegerQuantity($quantity);
            }

            $rows = $this->inboundRows($movement, $documentItemType, $documentItemId, $quantity);

            if ($product->usesSerialTracking()) {
                $this->receiveSerials($movement, $product, $rows, $quantity);

                return;
            }

            foreach ($rows as $row) {
                $this->receiveLot($movement, $product, $row);
            }
        });
    }

    /**
     * Pergerakan keluar: mengurangi lot atau menandai serial sebagai dispatched.
     */
    public function allocateOutbound(
        StockMovement $movement,
        Product $product,
        string $documentItemType,
        int $documentItemId,
        bool $overrideExpired = false,
    ): void {
        if (! $product->requiresTracking()) {
            return;
        }

        DB::transaction(function () use ($movement, $product, $documentItemType, $documentItemId, $overrideExpired): void {
            if ($this->alreadyAllocated($movement)) {
                return;
            }

            $quantity = $this->amount($movement->quantity_out);

            if ($product->usesSerialTracking()) {
                $this->assertIntegerQuantity($quantity);
                $this->dispatchSerials($movement, $product, $quantity, $documentItemType, $documentItemId);

                return;
            }

            $allocations = $this->allocationsFor($documentItemType, $documentItemId);

            if ($allocations->isNotEmpty()) {
                $this->consumeExplicitLots($movement, $allocations, $quantity, $overrideExpired);

                return;
            }

            $this->consumeAutoLots($movement, $product, $quantity, $overrideExpired);
        });
    }

    /**
     * Membalik alokasi lot/serial dari movement asal. Idempoten: bila pembalik sudah
     * memiliki rincian lot, tidak ada yang diubah.
     */
    public function reverseForMovement(StockMovement $originalMovement, StockMovement $reversalMovement): void
    {
        DB::transaction(function () use ($originalMovement, $reversalMovement): void {
            // Lock baris pembalik dulu agar dua proses pembalik tidak lolos cek idempotensi bersamaan.
            $this->lockMovement($reversalMovement);

            if ($reversalMovement->lotAllocations()->exists()) {
                return;
            }

            $originals = $originalMovement->lotAllocations()->orderBy('id')->get();

            if ($originals->isEmpty()) {
                return;
            }

            // Kunci lot & serial dulu, baru muat ulang relasinya agar status/qty yang dibaca sudah terkunci.
            $this->lockRows($originals);
            $originals = $originalMovement->lotAllocations()->with(['lot', 'serial'])->orderBy('id')->get();

            $isOutbound = $this->amount($originalMovement->quantity_out) !== self::ZERO;
            $returnedSerialStatus = $originalMovement->movement_type === self::MOVEMENT_SALES_RETURN
                ? ProductSerial::STATUS_DISPATCHED
                : ProductSerial::STATUS_SCRAPPED;

            foreach ($originals as $original) {
                if ($isOutbound) {
                    $this->restoreAfterOutbound($original, $reversalMovement);
                } else {
                    $this->withdrawAfterInbound($original, $reversalMovement, $originalMovement, $returnedSerialStatus);
                }
            }
        });
    }

    /**
     * Mengunci baris movement target agar cek idempotensi tidak balapan (TOCTOU).
     */
    private function lockMovement(StockMovement $movement): void
    {
        StockMovement::query()->whereKey($movement->id)->lockForUpdate()->first();
    }

    /**
     * Cek idempotensi setelah movement dikunci.
     */
    private function alreadyAllocated(StockMovement $movement): bool
    {
        $this->lockMovement($movement);

        return $movement->lotAllocations()->exists();
    }

    /**
     * Baris masuk: alokasi eksplisit dokumen, atau fallback dari movement sumber
     * (retur penjualan -> DO asal, transfer masuk -> dispatch asal).
     *
     * @return list<LotRow>
     */
    private function inboundRows(StockMovement $movement, string $documentItemType, int $documentItemId, string $quantity): array
    {
        $allocations = $this->allocationsFor($documentItemType, $documentItemId);

        if ($allocations->isNotEmpty()) {
            $this->assertAllocationRows($allocations, $movement, $quantity);

            return $allocations->map(fn (DocumentLotAllocation $allocation): array => [
                'lot_number' => $allocation->lot_number,
                'expiry_date' => $allocation->expiry_date,
                'quantity' => $this->amount($allocation->quantity),
                'serial_number' => $this->normalizedSerial($allocation->serial_number),
                'product_lot_id' => $allocation->product_lot_id,
            ])->values()->all();
        }

        $rows = $this->sourceRows($movement, $quantity);

        if ($rows === []) {
            $this->throwAllocationRequired();
        }

        return $rows;
    }

    /**
     * Mengambil baris lot/serial dari movement sumber sampai kuantitas terpenuhi.
     *
     * Retur parsial bertahap: serial sumber yang saat ini sudah `in_stock` (sudah dipulihkan
     * oleh retur sebelumnya) dilewati, sehingga retur kedua mengambil sisa yang masih dispatched.
     *
     * @return list<LotRow>
     */
    private function sourceRows(StockMovement $movement, string $quantity): array
    {
        $source = $this->sourceMovement($movement);

        if ($source === null) {
            return [];
        }

        $picked = [];
        $remaining = $quantity;
        $alreadyReturned = $movement->movement_type === self::MOVEMENT_POS_RETURN
            ? $this->previouslyReturnedLots($movement)
            : [];

        foreach ($source->lotAllocations()->with(['lot', 'serial'])->orderBy('id')->get() as $row) {
            if (bccomp($remaining, self::ZERO, self::SCALE) <= 0) {
                break;
            }

            // Serial yang sudah kembali in_stock di gudang asal (retur sebelumnya) dilewati.
            if ($row->serial !== null
                && $row->serial->status === ProductSerial::STATUS_IN_STOCK
                && (int) $row->serial->warehouse_id === (int) $source->warehouse_id) {
                continue;
            }

            $take = $row->serial !== null ? self::ONE : $this->minAmount($this->amount($row->quantity), $remaining);

            // Retur POS bertahap: kuantitas lot yang sudah dikembalikan refund sebelumnya tidak boleh
            // diambil ulang, agar lot pertama tidak dipulihkan melebihi alokasi penjualan asal.
            if ($row->serial === null && $row->product_lot_id !== null) {
                $available = bcsub(
                    $this->amount($row->quantity),
                    $alreadyReturned[(int) $row->product_lot_id] ?? self::ZERO,
                    self::SCALE,
                );
                $take = $this->minAmount($available, $remaining);

                if (! $this->isPositive($take)) {
                    continue;
                }
            }

            $picked[] = [
                'lot_number' => $row->lot?->lot_number,
                'expiry_date' => $row->lot?->expiry_date,
                'quantity' => $take,
                'serial_number' => $row->serial?->serial_number,
                // Lot gudang asal tidak boleh ditautkan mentah ke gudang tujuan (B6).
                'product_lot_id' => $this->lotInWarehouse($row->product_lot_id, $movement),
            ];

            $remaining = bcsub($remaining, $take, self::SCALE);
        }

        return bccomp($remaining, self::ZERO, self::SCALE) > 0 ? [] : $picked;
    }

    /**
     * Lot tujuan hanya ditautkan bila lot tersebut ada di gudang movement; selain itu null.
     */
    private function lotInWarehouse(?int $lotId, StockMovement $movement): ?int
    {
        if ($lotId === null) {
            return null;
        }

        $exists = ProductLot::query()
            ->whereKey($lotId)
            ->where('warehouse_id', $movement->warehouse_id)
            ->exists();

        return $exists ? $lotId : null;
    }

    /**
     * Movement asal untuk fallback: retur penjualan menunjuk DO asal, transfer masuk menunjuk dispatch.
     */
    private function sourceMovement(StockMovement $movement): ?StockMovement
    {
        if ($movement->movement_type === self::MOVEMENT_SALES_RETURN) {
            $deliveryItemId = SalesReturnItem::query()
                ->whereKey($movement->source_line_id)
                ->value('delivery_order_item_id');

            if ($deliveryItemId === null) {
                return null;
            }

            return StockMovement::query()
                ->where('reference_type', DeliveryOrder::class)
                ->where('movement_type', 'sales')
                ->where('source_line_id', $deliveryItemId)
                ->first();
        }

        if ($movement->movement_type === self::MOVEMENT_TRANSFER_IN) {
            return StockMovement::query()
                ->where('reference_type', StockTransfer::class)
                ->where('reference_id', $movement->reference_id)
                ->where('movement_type', 'transfer_out')
                ->where('source_line_id', $movement->source_line_id)
                ->first();
        }

        if ($movement->movement_type === self::MOVEMENT_POS_RETURN) {
            $orderId = $this->posOrderIdForReturn($movement);

            if ($orderId === null) {
                return null;
            }

            // Movement `pos_return` menunjuk baris `pos_order_items` asal; movement `sales` POS
            // menyimpan kunci yang sama sehingga lot/serial yang kembali deterministik.
            return StockMovement::query()
                ->where('reference_type', PosOrder::class)
                ->where('reference_id', $orderId)
                ->where('movement_type', 'sales')
                ->where('source_line_id', $movement->source_line_id)
                ->where('warehouse_id', $movement->warehouse_id)
                ->first();
        }

        return null;
    }

    /**
     * Kuantitas per lot yang sudah dipulihkan movement `pos_return` sebelumnya untuk baris pesanan
     * yang sama (retur parsial bertahap). Serial ditangani lewat status `in_stock` di sourceRows().
     *
     * @return array<int, string>
     */
    private function previouslyReturnedLots(StockMovement $movement): array
    {
        $orderId = $this->posOrderIdForReturn($movement);

        if ($orderId === null) {
            return [];
        }

        $refundIds = PosRefund::query()->where('pos_order_id', $orderId)->pluck('id');
        $movementIds = StockMovement::query()
            ->where('movement_type', self::MOVEMENT_POS_RETURN)
            ->where('source_line_id', $movement->source_line_id)
            ->where('warehouse_id', $movement->warehouse_id)
            ->where('id', '!=', $movement->id)
            ->where(function (Builder $query) use ($orderId, $refundIds): void {
                $query->where(function (Builder $order) use ($orderId): void {
                    $order->where('reference_type', PosOrder::class)->where('reference_id', $orderId);
                })->orWhere(function (Builder $refund) use ($refundIds): void {
                    $refund->where('reference_type', PosRefund::class)->whereIn('reference_id', $refundIds);
                });
            })
            ->pluck('id');

        if ($movementIds->isEmpty()) {
            return [];
        }

        $totals = [];

        foreach (StockMovementLot::query()->whereIn('stock_movement_id', $movementIds)->get() as $row) {
            if ($row->product_lot_id === null) {
                continue;
            }

            $lotId = (int) $row->product_lot_id;
            $totals[$lotId] = bcadd($totals[$lotId] ?? self::ZERO, $this->amount($row->quantity), self::SCALE);
        }

        return $totals;
    }

    /**
     * Pesanan asal movement `pos_return`: void menunjuk langsung PosOrder, refund menunjuk PosRefund.
     */
    private function posOrderIdForReturn(StockMovement $movement): ?int
    {
        if ($movement->reference_type === PosOrder::class) {
            return (int) $movement->reference_id;
        }

        if ($movement->reference_type === PosRefund::class) {
            $orderId = PosRefund::query()->whereKey($movement->reference_id)->value('pos_order_id');

            return $orderId === null ? null : (int) $orderId;
        }

        return null;
    }

    /**
     * @return Collection<int, DocumentLotAllocation>
     */
    private function allocationsFor(string $documentItemType, int $documentItemId): Collection
    {
        return DocumentLotAllocation::query()
            ->where('document_item_type', $documentItemType)
            ->where('document_item_id', $documentItemId)
            ->orderBy('id')
            ->get();
    }

    /**
     * Normalisasi input numerik: menerima float, integer, string desimal, notasi ilmiah, dan spasi.
     * Nilai tidak valid dianggap 0. Hasil selalu bilangan desimal skala 2 tanpa notasi ilmiah.
     */
    private function amount(mixed $raw): string
    {
        $text = is_scalar($raw) ? trim((string) $raw) : '';

        if ($text === '' || ! is_numeric($text)) {
            return self::ZERO;
        }

        // Notasi ilmiah (mis. 1.5E+2) dikonversi lewat float lalu diformat ulang tanpa eksponen.
        return number_format((float) $text, self::SCALE, '.', '');
    }

    private function minAmount(string $left, string $right): string
    {
        return bccomp($left, $right, self::SCALE) <= 0 ? $left : $right;
    }

    private function isPositive(string $amount): bool
    {
        return bccomp($amount, self::ZERO, self::SCALE) > 0;
    }

    /**
     * Nomor serial dinormalisasi: di-trim; kosong/whitespace menjadi null.
     */
    private function normalizedSerial(?string $serial): ?string
    {
        $trimmed = $serial === null ? '' : trim($serial);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * Kuantitas serial harus bilangan bulat (tanpa pecahan).
     */
    private function assertIntegerQuantity(string $quantity): void
    {
        if (bccomp(bcmod($quantity, '1', self::SCALE), self::ZERO, self::SCALE) !== 0) {
            throw ApiErrorException::translated(422, 'wms.serial_quantity_must_be_integer', 'wms_api.serial_quantity_must_be_integer');
        }
    }

    /**
     * Validasi alokasi inbound eksplisit: total harus sama dengan kuantitas; setiap baris > 0.
     * Baris serial wajib kuantitas 1.00, tidak boleh kosong, dan tidak boleh duplikat.
     *
     * @param  Collection<int, DocumentLotAllocation>  $allocations
     */
    private function assertAllocationRows(Collection $allocations, StockMovement $movement, string $quantity): void
    {
        $this->assertAllocatedTotal($allocations, $quantity);

        $serials = [];

        foreach ($allocations as $allocation) {
            $rowQty = $this->amount($allocation->quantity);

            if (! $this->isPositive($rowQty)) {
                $this->throwAllocationRequired();
            }

            if ($allocation->serial_number === null && $allocation->product_serial_id === null) {
                continue;
            }

            $serial = $this->normalizedSerial($allocation->serial_number);

            if ($serial === null || bccomp($rowQty, self::ONE, self::SCALE) !== 0 || in_array($serial, $serials, true)) {
                $this->throwAllocationRequired();
            }

            $serials[] = $serial;
        }
    }

    /**
     * @param  Collection<int, DocumentLotAllocation>  $allocations
     */
    private function assertAllocatedTotal(Collection $allocations, string $quantity): void
    {
        $total = $allocations->reduce(
            fn (string $carry, DocumentLotAllocation $allocation): string => bcadd($carry, $this->amount($allocation->quantity), self::SCALE),
            self::ZERO,
        );

        if (bccomp($total, $quantity, self::SCALE) !== 0) {
            $this->throwAllocationRequired();
        }
    }

    /**
     * @param  LotRow  $row
     */
    private function receiveLot(StockMovement $movement, Product $product, array $row): void
    {
        if ($row['lot_number'] === null) {
            $this->throwAllocationRequired();
        }

        $lot = ProductLot::query()
            ->where('warehouse_id', $movement->warehouse_id)
            ->where('product_id', $product->id)
            ->where('lot_number', $row['lot_number'])
            ->lockForUpdate()
            ->first();

        $unitCost = $this->amount($movement->unit_cost);

        if ($lot === null) {
            $owner = $this->warehouseOwnership($movement);
            $lot = ProductLot::query()->create([
                'branch_id' => $owner['branch_id'],
                'company_id' => $owner['company_id'],
                'product_id' => $product->id,
                'warehouse_id' => $movement->warehouse_id,
                'lot_number' => $row['lot_number'],
                'expiry_date' => $row['expiry_date'],
                'qty_on_hand' => self::ZERO,
                'qty_reserved' => self::ZERO,
                'unit_cost' => $unitCost,
                'status' => ProductLot::STATUS_ACTIVE,
            ]);
        }

        $expiry = $row['expiry_date'] ?? $lot->expiry_date;
        $status = in_array($lot->status, [ProductLot::STATUS_QUARANTINE, ProductLot::STATUS_REJECTED], true)
            ? $lot->status
            : $this->statusFor($expiry, $movement->moved_at);

        $lot->forceFill([
            'expiry_date' => $expiry,
            'qty_on_hand' => bcadd($this->amount($lot->qty_on_hand), $row['quantity'], self::SCALE),
            'unit_cost' => $unitCost,
            'status' => $status,
        ])->save();

        $this->writeMovementLot($movement, $lot->id, null, $row['quantity'], $unitCost);
    }

    /**
     * @param  list<LotRow>  $rows
     */
    private function receiveSerials(StockMovement $movement, Product $product, array $rows, string $quantity): void
    {
        if (count($rows) !== (int) $quantity) {
            $this->throwAllocationRequired();
        }

        $unitCost = $this->amount($movement->unit_cost);
        $owner = $this->warehouseOwnership($movement);

        foreach ($rows as $row) {
            $serialNumber = $row['serial_number'];

            if ($serialNumber === null || $serialNumber === '') {
                $this->throwAllocationRequired();
            }

            $existing = ProductSerial::query()
                ->where('product_id', $product->id)
                ->where('serial_number', $serialNumber)
                ->lockForUpdate()
                ->first();

            if ($existing !== null && in_array($existing->status, [ProductSerial::STATUS_IN_STOCK, ProductSerial::STATUS_RESERVED], true)) {
                throw ApiErrorException::translated(422, 'wms.serial_already_in_stock', 'wms_api.serial_already_in_stock');
            }

            $attributes = [
                'branch_id' => $owner['branch_id'],
                'company_id' => $owner['company_id'],
                'warehouse_id' => $movement->warehouse_id,
                'product_lot_id' => $row['product_lot_id'],
                'status' => ProductSerial::STATUS_IN_STOCK,
                'delivery_order_item_id' => null,
            ];

            try {
                $serial = $existing ?? new ProductSerial(['product_id' => $product->id, 'serial_number' => $serialNumber]);
                $serial->forceFill($attributes)->save();
            } catch (QueryException $e) {
                // 1062 / SQLSTATE 23000: duplicate entry akibat race antar proses.
                if ($this->isDuplicateKey($e)) {
                    throw ApiErrorException::translated(422, 'wms.serial_already_in_stock', 'wms_api.serial_already_in_stock');
                }

                throw $e;
            }

            $this->writeMovementLot($movement, $row['product_lot_id'], $serial->id, self::ONE, $unitCost);
        }
    }

    private function isDuplicateKey(QueryException $e): bool
    {
        return (string) $e->getCode() === '23000' || (int) ($e->errorInfo[1] ?? 0) === 1062;
    }

    private function dispatchSerials(
        StockMovement $movement,
        Product $product,
        string $quantity,
        string $documentItemType,
        int $documentItemId,
    ): void {
        $allocations = $this->allocationsFor($documentItemType, $documentItemId);
        $count = (int) $quantity;

        if ($allocations->isNotEmpty()) {
            $this->assertSerialAllocations($allocations, $quantity);
            $serials = $this->lockSerialsFromAllocations($allocations, $movement, $product);
            $uniqueSerials = $serials->pluck('serial_number')->unique()->count();

            if ($allocations->count() !== $count || $uniqueSerials !== $count) {
                throw ApiErrorException::translated(422, 'wms.serial_insufficient', 'wms_api.serial_insufficient');
            }
        } else {
            $serials = $this->autoPickSerials($movement, $product, $count);
        }

        if ($serials->count() !== $count) {
            throw ApiErrorException::translated(422, 'wms.serial_insufficient', 'wms_api.serial_insufficient');
        }

        // FK delivery_order_item_id hanya diisi bila baris DO-nya benar-benar ada.
        $deliveryItemId = $documentItemType === self::TYPE_DELIVERY_ORDER_ITEM
            && DB::table('delivery_order_items')->where('id', $documentItemId)->exists()
                ? $documentItemId
                : null;
        $unitCost = $this->amount($movement->unit_cost);

        foreach ($serials as $serial) {
            $serial->forceFill([
                'status' => ProductSerial::STATUS_DISPATCHED,
                'delivery_order_item_id' => $deliveryItemId ?? $serial->delivery_order_item_id,
            ])->save();

            $this->writeMovementLot($movement, $serial->product_lot_id, $serial->id, self::ONE, $unitCost);
        }
    }

    /**
     * Alokasi serial outbound eksplisit: setiap baris kuantitas 1.00, serial tidak kosong/duplikat.
     *
     * @param  Collection<int, DocumentLotAllocation>  $allocations
     */
    private function assertSerialAllocations(Collection $allocations, string $quantity): void
    {
        $this->assertAllocatedTotal($allocations, $quantity);

        $serials = [];

        foreach ($allocations as $allocation) {
            $serial = $this->normalizedSerial($allocation->serial_number);

            if ($serial === null || bccomp($this->amount($allocation->quantity), self::ONE, self::SCALE) !== 0 || in_array($serial, $serials, true)) {
                $this->throwAllocationRequired();
            }

            $serials[] = $serial;
        }
    }

    /**
     * @param  Collection<int, DocumentLotAllocation>  $allocations
     * @return Collection<int, ProductSerial>
     */
    private function lockSerialsFromAllocations(Collection $allocations, StockMovement $movement, Product $product): Collection
    {
        return ProductSerial::query()
            ->where('product_id', $product->id)
            ->where('warehouse_id', $movement->warehouse_id)
            ->where('status', ProductSerial::STATUS_IN_STOCK)
            ->whereIn('serial_number', $allocations->map(fn (DocumentLotAllocation $a): ?string => $this->normalizedSerial($a->serial_number))->filter()->unique()->values()->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * @return Collection<int, ProductSerial>
     */
    private function autoPickSerials(StockMovement $movement, Product $product, int $count): Collection
    {
        return ProductSerial::query()
            ->where('product_id', $product->id)
            ->where('warehouse_id', $movement->warehouse_id)
            ->where('status', ProductSerial::STATUS_IN_STOCK)
            ->orderBy('id')
            ->limit($count)
            ->lockForUpdate()
            ->get();
    }

    /**
     * Alokasi lot eksplisit: setiap baris > 0, produk & gudang harus cocok, total harus sama dengan qty.
     *
     * @param  Collection<int, DocumentLotAllocation>  $allocations
     */
    private function consumeExplicitLots(StockMovement $movement, Collection $allocations, string $quantity, bool $overrideExpired): void
    {
        $this->assertOverridePermission($overrideExpired);
        $this->assertAllocatedTotal($allocations, $quantity);

        $lots = $this->lockLotsById($allocations);

        foreach ($allocations as $allocation) {
            $rowQty = $this->amount($allocation->quantity);

            if (! $this->isPositive($rowQty)) {
                $this->throwAllocationRequired();
            }

            $lot = $lots[$allocation->product_lot_id] ?? null;

            if ($lot === null
                || (int) $lot->warehouse_id !== (int) $movement->warehouse_id
                || (int) $lot->product_id !== (int) $movement->product_id) {
                throw ApiErrorException::translated(422, 'wms.lot_insufficient', 'wms_api.lot_insufficient');
            }

            $this->assertLotUsable($lot, $movement, $overrideExpired, $rowQty);
            $this->debitLot($lot, $movement, $rowQty);
        }
    }

    /**
     * Picking otomatis FIFO/FEFO. Semua lot kandidat dikunci dalam urutan id ASC (deterministik),
     * lalu diurutkan ulang di PHP sesuai strategi, sehingga urutan lock konsisten dengan proses lain.
     */
    private function consumeAutoLots(StockMovement $movement, Product $product, string $quantity, bool $overrideExpired): void
    {
        $this->assertOverridePermission($overrideExpired);

        $candidates = $this->pickingQuery($movement, $product, $overrideExpired)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $lots = $this->sortForPicking($candidates, $product);
        $remaining = $quantity;

        foreach ($lots as $lot) {
            if (! $this->isPositive($remaining)) {
                break;
            }

            $take = $this->minAmount($lot->availableQuantity(), $remaining);

            if (! $this->isPositive($take)) {
                continue;
            }

            $this->debitLot($lot, $movement, $take);
            $remaining = bcsub($remaining, $take, self::SCALE);
        }

        if ($this->isPositive($remaining)) {
            throw ApiErrorException::translated(422, 'wms.lot_insufficient', 'wms_api.lot_insufficient');
        }
    }

    /**
     * Mengurutkan koleksi yang sudah terkunci. FEFO: expiry NULL di belakang, lalu expiry, lalu id.
     * FIFO: created_at, lalu id. Konsisten dengan urutan SQL di {@see pickingQuery()}.
     *
     * @param  Collection<int, ProductLot>  $lots
     * @return Collection<int, ProductLot>
     */
    private function sortForPicking(Collection $lots, Product $product): Collection
    {
        if ($product->picking_strategy === Product::PICKING_FEFO) {
            return $lots->sort(function (ProductLot $a, ProductLot $b): int {
                $aNull = $a->expiry_date === null ? 1 : 0;
                $bNull = $b->expiry_date === null ? 1 : 0;

                if ($aNull !== $bNull) {
                    return $aNull <=> $bNull;
                }

                $aTime = $a->expiry_date?->getTimestamp() ?? 0;
                $bTime = $b->expiry_date?->getTimestamp() ?? 0;

                return $aTime <=> $bTime ?: $a->id <=> $b->id;
            })->values();
        }

        return $lots->sort(function (ProductLot $a, ProductLot $b): int {
            $aTime = $a->created_at?->getTimestamp() ?? 0;
            $bTime = $b->created_at?->getTimestamp() ?? 0;

            return $aTime <=> $bTime ?: $a->id <=> $b->id;
        })->values();
    }

    /**
     * Override kedaluwarsa wajib izin `product_lot.override_expired` (gagal tertutup, 403).
     * Izin dibaca dari employee pengguna terautentikasi.
     */
    private function assertOverridePermission(bool $overrideExpired): void
    {
        if (! $overrideExpired) {
            return;
        }

        $user = Auth::user();
        $allowed = $user !== null && $user->employee?->hasPermission(self::PERMISSION_OVERRIDE_EXPIRED) === true;

        if (! $allowed) {
            throw ApiErrorException::translated(403, 'wms.override_expired_forbidden', 'wms_api.override_expired_forbidden');
        }
    }

    /**
     * Urutan picking: FIFO (created_at) atau FEFO (expiry terdekat, tanpa expiry di belakang).
     * Lot karantina tidak pernah dipilih otomatis.
     *
     * @return Builder<ProductLot>
     */
    private function pickingQuery(StockMovement $movement, Product $product, bool $overrideExpired): Builder
    {
        $statuses = $overrideExpired
            ? [ProductLot::STATUS_ACTIVE, ProductLot::STATUS_EXPIRED]
            : [ProductLot::STATUS_ACTIVE];

        $query = ProductLot::query()
            ->where('warehouse_id', $movement->warehouse_id)
            ->where('product_id', $product->id)
            ->whereIn('status', $statuses)
            ->whereColumn('qty_on_hand', '>', 'qty_reserved');

        if (! $overrideExpired) {
            $query->where(fn (Builder $expiry) => $expiry
                ->whereNull('expiry_date')
                ->orWhere('expiry_date', '>=', $this->movedDate($movement)->toDateString()));
        }

        return $query;
    }

    /**
     * @param  Collection<int, DocumentLotAllocation>  $allocations
     * @return array<int, ProductLot>
     */
    private function lockLotsById(Collection $allocations): array
    {
        $ids = $allocations->pluck('product_lot_id')->filter()->unique()->sort()->values()->all();

        return ProductLot::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id')
            ->all();
    }

    private function assertLotUsable(ProductLot $lot, StockMovement $movement, bool $overrideExpired, string $quantity): void
    {
        if ($lot->status === ProductLot::STATUS_QUARANTINE) {
            throw ApiErrorException::translated(422, 'wms.lot_quarantined', 'wms_api.lot_quarantined');
        }

        if ($lot->status === ProductLot::STATUS_REJECTED) {
            throw ApiErrorException::translated(422, 'wms.lot_rejected', 'wms_api.lot_rejected');
        }

        $isExpired = $lot->status === ProductLot::STATUS_EXPIRED
            || ($lot->expiry_date !== null && $lot->expiry_date->lt($this->movedDate($movement)));

        if ($isExpired && ! $overrideExpired) {
            throw ApiErrorException::translated(422, 'wms.lot_expired', 'wms_api.lot_expired');
        }

        if (bccomp($lot->availableQuantity(), $quantity, self::SCALE) < 0) {
            throw ApiErrorException::translated(422, 'wms.lot_insufficient', 'wms_api.lot_insufficient');
        }
    }

    private function debitLot(ProductLot $lot, StockMovement $movement, string $quantity): void
    {
        $onHand = bcsub($this->amount($lot->qty_on_hand), $quantity, self::SCALE);

        $lot->forceFill([
            'qty_on_hand' => $onHand,
            'status' => bccomp($onHand, self::ZERO, self::SCALE) <= 0 ? ProductLot::STATUS_DEPLETED : $lot->status,
        ])->save();

        $this->writeMovementLot($movement, $lot->id, null, $quantity, $this->amount($lot->unit_cost));
    }

    /**
     * Reversal pergerakan keluar: kembalikan qty lot / serial ke gudang asal.
     * Serial yang sudah `in_stock` menolak (422) agar tidak terjadi pemulihan ganda.
     */
    private function restoreAfterOutbound(StockMovementLot $original, StockMovement $reversalMovement): void
    {
        if ($original->serial !== null) {
            $serial = $original->serial;

            if ($serial->status === ProductSerial::STATUS_IN_STOCK) {
                throw ApiErrorException::translated(422, 'wms.serial_already_in_stock', 'wms_api.serial_already_in_stock');
            }

            $owner = $this->warehouseOwnership($reversalMovement);

            $serial->forceFill([
                'warehouse_id' => $reversalMovement->warehouse_id,
                'branch_id' => $owner['branch_id'],
                'company_id' => $owner['company_id'],
                'status' => ProductSerial::STATUS_IN_STOCK,
                'delivery_order_item_id' => null,
            ])->save();

            $this->writeMovementLot($reversalMovement, $original->product_lot_id, $original->product_serial_id, self::ONE, $this->amount($original->unit_cost));

            return;
        }

        $lot = $original->lot;

        if ($lot === null) {
            return;
        }

        $quantity = $this->amount($original->quantity);
        $expired = $lot->expiry_date !== null && $lot->expiry_date->lt($this->movedDate($reversalMovement));

        $lot->forceFill([
            'qty_on_hand' => bcadd($this->amount($lot->qty_on_hand), $quantity, self::SCALE),
            'status' => $this->restoredStatus($lot->status, $expired),
        ])->save();

        $this->writeMovementLot($reversalMovement, $lot->id, null, $quantity, $this->amount($original->unit_cost));
    }

    /**
     * Reversal pergerakan masuk: tarik kembali qty lot / serial. Menolak bila stok sudah keluar
     * atau serial sudah dipindah ke gudang lain.
     */
    private function withdrawAfterInbound(
        StockMovementLot $original,
        StockMovement $reversalMovement,
        StockMovement $originalMovement,
        string $serialStatus,
    ): void {
        if ($original->serial !== null) {
            $serial = $original->serial;

            if ($serial->status !== ProductSerial::STATUS_IN_STOCK
                || (int) $serial->warehouse_id !== (int) $originalMovement->warehouse_id) {
                throw ApiErrorException::translated(422, 'wms.serial_insufficient', 'wms_api.serial_insufficient');
            }

            // Mapping status: transfer masuk dibalik menjadi dispatched (masih di luar gudang ini).
            $mappedStatus = $originalMovement->movement_type === self::MOVEMENT_TRANSFER_IN
                ? ProductSerial::STATUS_DISPATCHED
                : $serialStatus;

            $serial->forceFill(['status' => $mappedStatus])->save();
            $this->writeMovementLot($reversalMovement, $original->product_lot_id, $original->product_serial_id, self::ONE, $this->amount($original->unit_cost));

            return;
        }

        $lot = $original->lot;

        if ($lot === null) {
            return;
        }

        $quantity = $this->amount($original->quantity);

        if (bccomp($lot->availableQuantity(), $quantity, self::SCALE) < 0) {
            throw ApiErrorException::translated(422, 'wms.lot_insufficient', 'wms_api.lot_insufficient');
        }

        $onHand = bcsub($this->amount($lot->qty_on_hand), $quantity, self::SCALE);

        $lot->forceFill([
            'qty_on_hand' => $onHand,
            'status' => bccomp($onHand, self::ZERO, self::SCALE) <= 0 ? ProductLot::STATUS_DEPLETED : $lot->status,
        ])->save();

        // Unit cost reversal mengikuti movement asal, bukan harga lot saat ini.
        $this->writeMovementLot($reversalMovement, $lot->id, null, $quantity, $this->amount($original->unit_cost));
    }

    /**
     * Status lot saat stok kembali: `quarantine` tetap; selain itu `expired` bila lewat kedaluwarsa, `active` bila tidak.
     */
    private function restoredStatus(string $current, bool $expired): string
    {
        if (in_array($current, [ProductLot::STATUS_QUARANTINE, ProductLot::STATUS_REJECTED], true)) {
            return $current;
        }

        return $expired ? ProductLot::STATUS_EXPIRED : ProductLot::STATUS_ACTIVE;
    }

    private function statusFor(?CarbonInterface $expiry, CarbonInterface $movedAt): string
    {
        return $expiry !== null && $expiry->lt($movedAt->copy()->startOfDay())
            ? ProductLot::STATUS_EXPIRED
            : ProductLot::STATUS_ACTIVE;
    }

    private function movedDate(StockMovement $movement): CarbonInterface
    {
        return $movement->moved_at->copy()->startOfDay();
    }

    /**
     * Cabang & perusahaan lot/serial mengikuti gudang movement (sumber kebenaran stok).
     * Produk tidak membawa company_id, dan branch_id produk boleh null.
     *
     * @return array{branch_id: int, company_id: ?int}
     */
    private function warehouseOwnership(StockMovement $movement): array
    {
        $branch = Warehouse::query()->whereKey($movement->warehouse_id)->with('branch')->firstOrFail()->branch;

        // Null-safe: gudang tanpa cabang tidak boleh menghasilkan error PHP; branch_id lot/serial NOT NULL.
        if ($branch === null) {
            throw ApiErrorException::translated(422, 'wms.lot_allocation_required', 'wms_api.lot_allocation_required');
        }

        return [
            'branch_id' => (int) $branch->id,
            'company_id' => $branch->company_id === null ? null : (int) $branch->company_id,
        ];
    }

    private function writeMovementLot(StockMovement $movement, ?int $lotId, ?int $serialId, string $quantity, string $unitCost): void
    {
        StockMovementLot::query()->create([
            'stock_movement_id' => $movement->id,
            'product_lot_id' => $lotId,
            'product_serial_id' => $serialId,
            'quantity' => $quantity,
            'unit_cost' => $unitCost,
        ]);
    }

    /**
     * Mengunci lot & serial terurut id ASC untuk mencegah deadlock.
     *
     * @param  Collection<int, StockMovementLot>  $originals
     */
    private function lockRows(Collection $originals): void
    {
        $lotIds = $originals->pluck('product_lot_id')->filter()->unique()->sort()->values()->all();
        $serialIds = $originals->pluck('product_serial_id')->filter()->unique()->sort()->values()->all();

        ProductLot::query()->whereIn('id', $lotIds)->orderBy('id')->lockForUpdate()->get();
        ProductSerial::query()->whereIn('id', $serialIds)->orderBy('id')->lockForUpdate()->get();
    }

    private function throwAllocationRequired(): never
    {
        throw ApiErrorException::translated(422, 'wms.lot_allocation_required', 'wms_api.lot_allocation_required');
    }
}

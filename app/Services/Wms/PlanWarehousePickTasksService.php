<?php

namespace App\Services\Wms;

use App\Exceptions\ApiErrorException;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\ProductSerial;
use App\Models\WarehouseBin;
use App\Models\WarehousePickTask;
use App\Models\WarehousePickTaskAllocation;
use App\Models\WarehousePickWave;
use App\Services\Inventory\SalesBackorderDeliveryGuard;
use App\Services\Inventory\SalesLineStockQuantity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Perencana tugas picking gelombang & batch (T5C1-PR4 #1317, T5C1-PR5 #1318).
 *
 * Urutan rencana:
 * 1. Kebutuhan per baris `DeliveryOrderItem` = `quantity_delivered` (kuantitas kirim DO ini).
 *    `quantity_ordered` adalah kuantitas baris SO penuh, bukan sisa; hanya dipakai sebagai
 *    fallback baris legacy/sintetis yang belum mencatat `quantity_delivered`.
 * 2. Produk ber-lot dialokasikan FIFO/FEFO dari `product_lots` (kuantitas tersedia =
 *    `qty_on_hand - qty_reserved`). Produk `none`/`serial` tidak memakai lot: stok gudang
 *    (`stock_movements` atau `ProductSerial` in-stock) diverifikasi lebih dulu.
 * 3. Setiap alokasi dipecah ke bin sumber yang masih memiliki saldo movement
 *    (`stock_movements` + `stock_movement_lots`), diurutkan `warehouse_bins.pick_sequence`.
 *    Bila belum ada saldo level bin, sisa kuantitas jatuh ke bin pickable pertama agar
 *    rencana tetap dapat dieksekusi (bin-level stock bersifat aditif).
 *
 * Mode `batch` menggabungkan kebutuhan identik (produk, lot, bin) lintas `DeliveryOrder`
 * menjadi satu tugas picking, lalu menyimpan porsi per pesanan di
 * `warehouse_pick_task_allocations` untuk sortasi ke staging bin.
 *
 * Kuantitas lot dan bin yang sudah direncanakan untuk baris sebelumnya (wave berjalan) DAN
 * kuantitas yang sudah dikomit ke wave aktif lain pada DO draft dikurangi dari state
 * perencanaan agar satu lot/bin tidak dialokasikan dua kali.
 *
 * Semua aritmetika memakai BCMath skala 4 (kolom tugas decimal(18,4)); tidak ada cast float.
 */
class PlanWarehousePickTasksService
{
    private const SCALE = 4;

    private const ZERO = '0.0000';

    /**
     * State lot per produk: product_id => list of {lot, remaining}.
     *
     * @var array<int, list<array{lot: ProductLot, remaining: string}>>
     */
    private array $lotState = [];

    /**
     * State saldo bin per kunci produk/lot: "product:lot" => (bin_id => remaining).
     *
     * @var array<string, array<int, string>>
     */
    private array $binState = [];

    /**
     * Saldo gudang yang belum dialokasikan wave berjalan per produk `none`/`serial`
     * (product_id => remaining). Dimutasi setiap baris agar dua baris DO dalam satu wave
     * tidak mengalokasikan stok yang sama (mis. 4 + 4 saat hanya ada 5).
     *
     * @var array<int, string>
     */
    private array $warehouseStockState = [];

    public function __construct(
        private readonly SalesLineStockQuantity $stockQuantities,
        private readonly SalesBackorderDeliveryGuard $backorderGuard,
    ) {}

    /**
     * Membuat tugas picking untuk seluruh baris DeliveryOrder pada wave.
     *
     * @param  list<int>  $deliveryOrderIds
     */
    public function execute(WarehousePickWave $wave, array $deliveryOrderIds): void
    {
        $this->lotState = [];
        $this->binState = [];
        $this->warehouseStockState = [];

        $orders = DeliveryOrder::query()
            ->whereIn('id', $deliveryOrderIds)
            ->with(['items.product'])
            ->orderBy('delivery_date')
            ->orderBy('id')
            ->get();

        $bins = $this->pickableBins((int) $wave->warehouse_id);

        if ($bins->isEmpty()) {
            throw ApiErrorException::translated(
                422,
                'wms.pick_wave_no_pickable_bin',
                'wms_api.pick_wave_no_pickable_bin',
            );
        }

        $allocations = [];
        $requested = [];

        foreach ($orders as $order) {
            foreach ($order->items as $item) {
                $remaining = $this->remainingQuantity($item);

                if (bccomp($remaining, self::ZERO, self::SCALE) <= 0) {
                    continue;
                }

                $requested[$item->sales_order_item_id] = bcadd($requested[$item->sales_order_item_id] ?? '0', $remaining, self::SCALE);

                foreach ($this->allocateItem($wave, $item, $bins, $remaining) as $row) {
                    $allocations[] = $row;
                }
            }
        }

        if ($allocations === []) {
            throw ApiErrorException::translated(422, 'wms.pick_wave_empty', 'wms_api.pick_wave_empty');
        }

        // Pesanan yang kurang tidak boleh diambilkan barang milik pesanan lain: pengirimannya akan ditolak (#2261), dan
        // stok yang terkomit di wave ini membuat wave pesanan pemiliknya gagal.
        $this->backorderGuard->assertDeliverable($requested, (int) $wave->warehouse_id);

        usort($allocations, fn (array $left, array $right): int => [
            $left['pick_sequence'],
            $left['source_bin_id'],
            $left['delivery_order_item_id'],
            $left['product_lot_id'],
        ] <=> [
            $right['pick_sequence'],
            $right['source_bin_id'],
            $right['delivery_order_item_id'],
            $right['product_lot_id'],
        ]);

        if ($wave->picking_mode === WarehousePickWave::PICKING_MODE_BATCH) {
            $this->createBatchTasks($wave, $allocations);

            return;
        }

        foreach ($allocations as $row) {
            $this->createTask($wave, $row, $row['delivery_order_id'], $row['delivery_order_item_id'], $row['qty']);
        }
    }

    /**
     * Kuantitas yang harus dipicking, dalam satuan stok seperti saldo bin dan lot.
     */
    private function remainingQuantity(DeliveryOrderItem $item): string
    {
        // `SaveDeliveryOrderDraftAction::syncItems` menyimpan `quantity_ordered` = kuantitas baris
        // SO penuh dan `quantity_delivered` = kuantitas kirim DO INI. Jadi kuantitas yang harus
        // dipicking adalah `quantity_delivered`, bukan selisihnya (selisih = 0 pada DO penuh).
        $delivered = $this->amount($item->quantity_delivered, self::SCALE);

        if (bccomp($delivered, self::ZERO, self::SCALE) > 0) {
            return $this->amount($this->stockQuantities->toDispatch($item), self::SCALE);
        }

        // Baris legacy/sintetis tanpa kuantitas kirim: jatuh ke kuantitas baris SO.
        return $this->amount($item->toStockQuantity((string) $item->quantity_ordered), self::SCALE);
    }

    /**
     * @param  Collection<int, WarehouseBin>  $bins
     * @return list<array{
     *     delivery_order_id: int,
     *     delivery_order_item_id: int,
     *     product_id: int,
     *     product_lot_id: int|null,
     *     source_bin_id: int,
     *     pick_sequence: int,
     *     qty: string
     * }>
     */
    private function allocateItem(
        WarehousePickWave $wave,
        DeliveryOrderItem $item,
        Collection $bins,
        string $remaining,
    ): array {
        $product = $item->product;

        if (! $product->usesLotTracking()) {
            return $this->allocateUnlotItem($wave, $item, $product, $bins, $remaining);
        }

        return $this->allocateTrackedItem($wave, $item, $product, $bins, $remaining);
    }

    /**
     * Produk `none`/`serial` tidak punya lot: verifikasi stok gudang lebih dulu, lalu alokasikan
     * ke bin berdasarkan saldo movement. Stok nol TIDAK boleh jatuh ke bin pertama.
     *
     * @param  Collection<int, WarehouseBin>  $bins
     * @return list<array<string, mixed>>
     */
    private function allocateUnlotItem(
        WarehousePickWave $wave,
        DeliveryOrderItem $item,
        Product $product,
        Collection $bins,
        string $remaining,
    ): array {
        $productId = (int) $product->id;

        if (! isset($this->warehouseStockState[$productId])) {
            $this->warehouseStockState[$productId] = $this->warehouseUncommittedQuantity($wave, $product);
        }

        $available = $this->warehouseStockState[$productId];

        if (bccomp($available, $remaining, self::SCALE) < 0) {
            throw $this->insufficientStock();
        }

        $this->warehouseStockState[$productId] = bcsub($available, $remaining, self::SCALE);

        return $this->taskRows(
            $item,
            $product,
            null,
            $bins,
            $this->binRows($wave, (int) $product->id, null),
            $remaining,
        );
    }

    /**
     * @param  Collection<int, WarehouseBin>  $bins
     * @return list<array<string, mixed>>
     */
    private function allocateTrackedItem(
        WarehousePickWave $wave,
        DeliveryOrderItem $item,
        Product $product,
        Collection $bins,
        string $remaining,
    ): array {
        $rows = [];

        foreach ($this->lotStateFor($wave, $product) as $index => $state) {
            if (bccomp($remaining, self::ZERO, self::SCALE) <= 0) {
                break;
            }

            $available = $state['remaining'];

            if (bccomp($available, self::ZERO, self::SCALE) <= 0) {
                continue;
            }

            $take = bccomp($available, $remaining, self::SCALE) < 0 ? $available : $remaining;

            $rows = [
                ...$rows,
                ...$this->taskRows(
                    $item,
                    $product,
                    (int) $state['lot']->id,
                    $bins,
                    $this->binRows($wave, (int) $product->id, (int) $state['lot']->id),
                    $take,
                ),
            ];

            $this->lotState[(int) $product->id][$index]['remaining'] = bcsub($available, $take, self::SCALE);
            $remaining = bcsub($remaining, $take, self::SCALE);
        }

        if (bccomp($remaining, self::ZERO, self::SCALE) > 0) {
            throw $this->insufficientStock();
        }

        return $rows;
    }

    private function insufficientStock(): ApiErrorException
    {
        return ApiErrorException::translated(
            422,
            'wms.pick_wave_insufficient_stock',
            'wms_api.pick_wave_insufficient_stock',
        );
    }

    /**
     * @param  Collection<int, WarehouseBin>  $bins
     * @param  array<int, string>  $availability  bin_id => sisa kuantitas (dimutasi saat dipakai)
     * @return list<array<string, mixed>>
     */
    private function taskRows(
        DeliveryOrderItem $item,
        Product $product,
        ?int $lotId,
        Collection $bins,
        array $availability,
        string $quantity,
    ): array {
        $rows = [];
        $remaining = $quantity;
        $binKey = $this->binKey((int) $product->id, $lotId);

        foreach ($bins as $bin) {
            if (bccomp($remaining, self::ZERO, self::SCALE) <= 0) {
                break;
            }

            $available = $availability[(int) $bin->id] ?? self::ZERO;

            if (bccomp($available, self::ZERO, self::SCALE) <= 0) {
                continue;
            }

            $take = bccomp($available, $remaining, self::SCALE) < 0 ? $available : $remaining;

            $rows[] = $this->taskRow($item, $product, $lotId, $bin, $take);
            $this->binState[$binKey][(int) $bin->id] = bcsub($available, $take, self::SCALE);
            $remaining = bcsub($remaining, $take, self::SCALE);
        }

        if (bccomp($remaining, self::ZERO, self::SCALE) > 0) {
            // Belum ada saldo level bin (mis. data lama level gudang): rencanakan di bin pertama.
            $rows[] = $this->taskRow($item, $product, $lotId, $bins->first(), $remaining);
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function taskRow(
        DeliveryOrderItem $item,
        Product $product,
        ?int $lotId,
        WarehouseBin $bin,
        string $quantity,
    ): array {
        return [
            'delivery_order_id' => (int) $item->delivery_order_id,
            'delivery_order_item_id' => (int) $item->id,
            'product_id' => (int) $product->id,
            'product_lot_id' => $lotId,
            'source_bin_id' => (int) $bin->id,
            'pick_sequence' => (int) $bin->pick_sequence,
            'qty' => bcadd($quantity, '0', self::SCALE),
        ];
    }

    /**
     * Mode batch: gabungkan kebutuhan identik (produk, lot, bin) lintas pesanan.
     *
     * @param  list<array<string, mixed>>  $allocations
     */
    private function createBatchTasks(WarehousePickWave $wave, array $allocations): void
    {
        if ($wave->staging_bin_id === null) {
            throw ApiErrorException::translated(
                422,
                'wms.pick_wave_staging_bin_required',
                'wms_api.pick_wave_staging_bin_required',
            );
        }

        $groups = [];

        foreach ($allocations as $row) {
            $key = $row['product_id'] . ':' . ($row['product_lot_id'] ?? 'none') . ':' . $row['source_bin_id'];

            $groups[$key] ??= ['row' => $row, 'qty' => self::ZERO, 'allocations' => []];
            $groups[$key]['qty'] = bcadd($groups[$key]['qty'], $row['qty'], self::SCALE);
            $groups[$key]['allocations'][] = $row;
        }

        uasort($groups, fn (array $left, array $right): int => [
            $left['row']['pick_sequence'],
            $left['row']['source_bin_id'],
        ] <=> [
            $right['row']['pick_sequence'],
            $right['row']['source_bin_id'],
        ]);

        foreach ($groups as $group) {
            $task = $this->createTask($wave, $group['row'], null, null, $group['qty']);

            foreach ($group['allocations'] as $allocation) {
                WarehousePickTaskAllocation::query()->create([
                    'company_id' => $wave->company_id,
                    'warehouse_pick_task_id' => $task->id,
                    'delivery_order_id' => $allocation['delivery_order_id'],
                    'delivery_order_item_id' => $allocation['delivery_order_item_id'],
                    'target_staging_bin_id' => $wave->staging_bin_id,
                    'allocated_qty' => $allocation['qty'],
                    'sorted_qty' => self::ZERO,
                    'status' => WarehousePickTaskAllocation::STATUS_PENDING,
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function createTask(
        WarehousePickWave $wave,
        array $row,
        ?int $deliveryOrderId,
        ?int $deliveryOrderItemId,
        string $quantity,
    ): WarehousePickTask {
        return WarehousePickTask::query()->create([
            'company_id' => $wave->company_id,
            'warehouse_pick_wave_id' => $wave->id,
            'delivery_order_id' => $deliveryOrderId,
            'delivery_order_item_id' => $deliveryOrderItemId,
            'product_id' => $row['product_id'],
            'product_lot_id' => $row['product_lot_id'],
            'source_bin_id' => $row['source_bin_id'],
            'target_staging_bin_id' => $wave->staging_bin_id,
            'pick_sequence' => $row['pick_sequence'],
            'requested_qty' => $quantity,
            'picked_qty' => self::ZERO,
            'status' => WarehousePickTask::STATUS_PENDING,
        ]);
    }

    /**
     * Bin aktif dan pickable, diurutkan menurut jalur picking gudang.
     *
     * @return Collection<int, WarehouseBin>
     */
    private function pickableBins(int $warehouseId): Collection
    {
        return WarehouseBin::query()
            ->where('warehouse_id', $warehouseId)
            ->where('is_active', true)
            ->where('is_pickable', true)
            ->orderBy('pick_sequence')
            ->orderBy('code')
            ->orderBy('id')
            ->get();
    }

    /**
     * State lot per produk untuk wave berjalan (dimuat sekali, lalu dikurangi saat dipakai).
     * Saldo lot dikurangi kuantitas yang sudah dikomit ke wave aktif lain pada DO draft.
     *
     * @return list<array{lot: ProductLot, remaining: string}>
     */
    private function lotStateFor(WarehousePickWave $wave, Product $product): array
    {
        $productId = (int) $product->id;

        if (isset($this->lotState[$productId])) {
            return $this->lotState[$productId];
        }

        $warehouseId = (int) $wave->warehouse_id;

        $this->lotState[$productId] = $this->pickingLots($warehouseId, $productId, $product)
            ->map(function (ProductLot $lot) use ($wave, $warehouseId, $productId): array {
                $available = $this->amount($lot->availableQuantity(), self::SCALE);
                $committed = $this->committedQuantity($wave, $warehouseId, $productId, (int) $lot->id);
                $remaining = bcsub($available, $committed, self::SCALE);

                return [
                    'lot' => $lot,
                    'remaining' => bccomp($remaining, self::ZERO, self::SCALE) > 0 ? $remaining : self::ZERO,
                ];
            })
            ->values()
            ->all();

        return $this->lotState[$productId];
    }

    /**
     * Lot aktif yang layak dipicking, urut FIFO/FEFO sesuai strategi produk.
     *
     * @return Collection<int, ProductLot>
     */
    private function pickingLots(int $warehouseId, int $productId, Product $product): Collection
    {
        $lots = ProductLot::query()
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->where('status', ProductLot::STATUS_ACTIVE)
            ->whereColumn('qty_on_hand', '>', 'qty_reserved')
            ->where(function ($query): void {
                $query->whereNull('expiry_date')
                    ->orWhereDate('expiry_date', '>=', now()->toDateString());
            })
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($product->picking_strategy === Product::PICKING_FEFO) {
            return $lots->sort(function (ProductLot $left, ProductLot $right): int {
                $leftNull = $left->expiry_date === null ? 1 : 0;
                $rightNull = $right->expiry_date === null ? 1 : 0;

                if ($leftNull !== $rightNull) {
                    return $leftNull <=> $rightNull;
                }

                $leftTime = $left->expiry_date?->getTimestamp() ?? 0;
                $rightTime = $right->expiry_date?->getTimestamp() ?? 0;

                return $leftTime <=> $rightTime ?: $left->id <=> $right->id;
            })->values();
        }

        return $lots->sort(function (ProductLot $left, ProductLot $right): int {
            $leftTime = $left->created_at?->getTimestamp() ?? 0;
            $rightTime = $right->created_at?->getTimestamp() ?? 0;

            return $leftTime <=> $rightTime ?: $left->id <=> $right->id;
        })->values();
    }

    /**
     * Saldo per bin dari pergerakan stok. Produk ber-lot memakai `stock_movement_lots`;
     * produk tanpa lot memakai kuantitas movement langsung. Saldo dikurangi kuantitas yang
     * sudah dikomit ke wave aktif lain pada DO draft. State disimpan agar alokasi baris
     * berikutnya tidak memakai saldo bin yang sama.
     *
     * @return array<int, string> bin_id => kuantitas (>= 0)
     */
    private function binRows(WarehousePickWave $wave, int $productId, ?int $lotId): array
    {
        $binKey = $this->binKey($productId, $lotId);

        if (isset($this->binState[$binKey])) {
            return $this->binState[$binKey];
        }

        $warehouseId = (int) $wave->warehouse_id;

        $query = $lotId === null
            ? DB::table('stock_movements')
                ->selectRaw('warehouse_bin_id as bin_id, SUM(quantity_in - quantity_out) as qty')
                ->where('warehouse_id', $warehouseId)
                ->where('product_id', $productId)
                ->whereNotNull('warehouse_bin_id')
                ->groupBy('warehouse_bin_id')
            : DB::table('stock_movements')
                ->join('stock_movement_lots', 'stock_movement_lots.stock_movement_id', '=', 'stock_movements.id')
                ->selectRaw(
                    'stock_movements.warehouse_bin_id as bin_id, '
                    . 'SUM(stock_movement_lots.quantity * SIGN(stock_movements.quantity_in - stock_movements.quantity_out)) as qty',
                )
                ->where('stock_movements.warehouse_id', $warehouseId)
                ->where('stock_movements.product_id', $productId)
                ->where('stock_movement_lots.product_lot_id', $lotId)
                ->whereNotNull('stock_movements.warehouse_bin_id')
                ->groupBy('stock_movements.warehouse_bin_id');

        $committed = $this->committedBinQuantities($wave, $warehouseId, $productId, $lotId);
        $availability = [];

        foreach ($query->get() as $row) {
            $quantity = $this->amount($row->qty, self::SCALE);
            $reserved = $committed[(int) $row->bin_id] ?? self::ZERO;
            $net = bcsub($quantity, $reserved, self::SCALE);

            if (bccomp($net, self::ZERO, self::SCALE) > 0) {
                $availability[(int) $row->bin_id] = $net;
            }
        }

        $this->binState[$binKey] = $availability;

        return $availability;
    }

    /**
     * Stok gudang yang belum dikomit untuk produk `none`/`serial`, setelah dikurangi
     * kuantitas yang sudah direncanakan wave aktif lain pada DO draft.
     */
    private function warehouseUncommittedQuantity(WarehousePickWave $wave, Product $product): string
    {
        $warehouseId = (int) $wave->warehouse_id;
        $productId = (int) $product->id;

        if ($product->usesSerialTracking()) {
            $onHand = ProductSerial::query()
                ->where('warehouse_id', $warehouseId)
                ->where('product_id', $productId)
                ->where('status', ProductSerial::STATUS_IN_STOCK)
                ->count();
        } else {
            $onHand = DB::table('stock_movements')
                ->selectRaw('COALESCE(SUM(quantity_in - quantity_out), 0) as qty')
                ->where('warehouse_id', $warehouseId)
                ->where('product_id', $productId)
                ->value('qty');
        }

        $available = bcsub(
            $this->amount($onHand, self::SCALE),
            $this->committedQuantity($wave, $warehouseId, $productId, null),
            self::SCALE,
        );

        return bccomp($available, self::ZERO, self::SCALE) > 0 ? $available : self::ZERO;
    }

    /**
     * Kuantitas produk/lot yang sudah direncanakan wave aktif lain (DO draft) di gudang yang sama.
     */
    private function committedQuantity(
        WarehousePickWave $wave,
        int $warehouseId,
        int $productId,
        ?int $lotId,
    ): string {
        $taskQuantity = $this->amount(
            $this->committedTaskQuery($wave, $warehouseId, $productId, $lotId)->sum('requested_qty'),
            self::SCALE,
        );

        $batchQuantity = self::ZERO;

        foreach ($this->committedBatchAllocationQuery($wave, $warehouseId, $productId, $lotId)
            ->pluck('warehouse_pick_task_allocations.allocated_qty') as $allocatedQty) {
            $batchQuantity = bcadd($batchQuantity, $this->amount($allocatedQty, self::SCALE), self::SCALE);
        }

        return bcadd($taskQuantity, $batchQuantity, self::SCALE);
    }

    /**
     * @return array<int, string> bin_id => kuantitas terkomit
     */
    private function committedBinQuantities(
        WarehousePickWave $wave,
        int $warehouseId,
        int $productId,
        ?int $lotId,
    ): array {
        $committed = [];

        foreach ($this->committedTaskQuery($wave, $warehouseId, $productId, $lotId)
            ->selectRaw('source_bin_id, SUM(requested_qty) as qty')
            ->groupBy('source_bin_id')
            ->get()
            ->map(fn (WarehousePickTask $task): array => $task->toArray()) as $row) {
            $committed[(int) $row['source_bin_id']] = $this->amount($row['qty'], self::SCALE);
        }

        foreach ($this->committedBatchAllocationQuery($wave, $warehouseId, $productId, $lotId)
            ->get([
                'warehouse_pick_tasks.source_bin_id as bin_id',
                'warehouse_pick_task_allocations.allocated_qty as qty',
            ])
            ->map(fn (WarehousePickTaskAllocation $allocation): array => $allocation->toArray()) as $row) {
            $binId = (int) $row['bin_id'];
            $committed[$binId] = bcadd(
                $committed[$binId] ?? self::ZERO,
                $this->amount($row['qty'], self::SCALE),
                self::SCALE,
            );
        }

        foreach ($this->committedBatchAllocationQuery($wave, $warehouseId, $productId, $lotId)
            ->get([
                'warehouse_pick_tasks.source_bin_id as bin_id',
                'warehouse_pick_task_allocations.allocated_qty as qty',
            ]) as $row) {
            $binId = (int) $row->getAttribute('bin_id');
            $committed[$binId] = bcadd(
                $committed[$binId] ?? self::ZERO,
                $this->amount($row->getAttribute('qty'), self::SCALE),
                self::SCALE,
            );
        }

        return $committed;
    }

    /**
     * Tugas non-cancelled pada wave aktif lain (bukan wave berjalan) untuk produk/lot yang sama,
     * terbatas pada DO draft di gudang yang sama.
     *
     * @return Builder<WarehousePickTask>
     */
    private function committedTaskQuery(
        WarehousePickWave $wave,
        int $warehouseId,
        int $productId,
        ?int $lotId,
    ): Builder {
        return WarehousePickTask::query()
            ->where('product_id', $productId)
            ->where('status', '!=', WarehousePickTask::STATUS_CANCELLED)
            ->where('warehouse_pick_wave_id', '!=', (int) $wave->id)
            ->when(
                $lotId === null,
                fn ($query) => $query->whereNull('product_lot_id'),
                fn ($query) => $query->where('product_lot_id', $lotId),
            )
            ->whereHas('wave', fn ($query) => $query
                ->where('warehouse_id', $warehouseId)
                ->whereIn('status', WarehousePickWave::ACTIVE_STATUSES))
            ->whereHas('deliveryOrder', fn ($query) => $query->where('status', DeliveryOrder::STATUS_DRAFT));
    }

    /**
     * Alokasi batch pada wave aktif lain untuk produk/lot yang sama, dengan DO draft.
     *
     * Tugas batch menyimpan `delivery_order_id` null (porsi per pesanan ada di tabel alokasi),
     * sehingga `committedTaskQuery()` tidak menghitungnya. Query ini mengurangi komitmen wave
     * batch aktif dari stok yang tersedia agar satu lot/bin tidak dialokasikan dua kali.
     *
     * @return Builder<WarehousePickTaskAllocation>
     */
    private function committedBatchAllocationQuery(
        WarehousePickWave $wave,
        int $warehouseId,
        int $productId,
        ?int $lotId,
    ): Builder {
        return WarehousePickTaskAllocation::query()
            ->join(
                'warehouse_pick_tasks',
                'warehouse_pick_tasks.id',
                '=',
                'warehouse_pick_task_allocations.warehouse_pick_task_id',
            )
            ->join(
                'warehouse_pick_waves',
                'warehouse_pick_waves.id',
                '=',
                'warehouse_pick_tasks.warehouse_pick_wave_id',
            )
            ->where('warehouse_pick_task_allocations.status', '!=', WarehousePickTaskAllocation::STATUS_CANCELLED)
            ->where('warehouse_pick_tasks.status', '!=', WarehousePickTask::STATUS_CANCELLED)
            ->where('warehouse_pick_tasks.product_id', $productId)
            ->where('warehouse_pick_tasks.warehouse_pick_wave_id', '!=', (int) $wave->id)
            ->when(
                $lotId === null,
                fn ($query) => $query->whereNull('warehouse_pick_tasks.product_lot_id'),
                fn ($query) => $query->where('warehouse_pick_tasks.product_lot_id', $lotId),
            )
            ->where('warehouse_pick_waves.warehouse_id', $warehouseId)
            ->whereIn('warehouse_pick_waves.status', WarehousePickWave::ACTIVE_STATUSES)
            ->whereHas('deliveryOrder', fn ($query) => $query->where('status', DeliveryOrder::STATUS_DRAFT));
    }

    private function binKey(int $productId, ?int $lotId): string
    {
        return $productId . ':' . ($lotId ?? 'none');
    }

    /**
     * Normalisasi nilai numerik DB menjadi desimal BCMath; nilai tidak valid menjadi nol.
     */
    private function amount(mixed $raw, int $scale): string
    {
        $text = is_scalar($raw) ? trim((string) $raw) : '';

        if ($text === '' || ! is_numeric($text)) {
            return bcadd('0', '0', $scale);
        }

        // Tolak notasi ilmiah: data DB selalu desimal biasa; string aneh dianggap nol.
        if (str_contains($text, 'e') || str_contains($text, 'E')) {
            return bcadd('0', '0', $scale);
        }

        return bcadd($text, '0', $scale);
    }
}

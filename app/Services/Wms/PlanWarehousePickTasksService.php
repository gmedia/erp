<?php

namespace App\Services\Wms;

use App\Exceptions\ApiErrorException;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\WarehouseBin;
use App\Models\WarehousePickTask;
use App\Models\WarehousePickWave;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Perencana tugas picking gelombang (T5C1-PR4, #1317).
 *
 * Urutan rencana:
 * 1. Kebutuhan per baris `DeliveryOrderItem` = `quantity_ordered - quantity_delivered`.
 * 2. Produk ber-lot dialokasikan FIFO/FEFO dari `product_lots` (kuantitas tersedia =
 *    `qty_on_hand - qty_reserved`); produk tanpa lot memakai satu baris tanpa lot.
 * 3. Setiap alokasi lot dipecah ke bin sumber yang masih memiliki saldo movement
 *    (`stock_movements` + `stock_movement_lots`), diurutkan `warehouse_bins.pick_sequence`.
 *    Bila belum ada saldo level bin, seluruh kuantitas jatuh ke bin pickable pertama agar
 *    rencana tetap dapat dieksekusi (bin-level stock bersifat aditif).
 *
 * Kuantitas lot dan bin yang sudah direncanakan untuk baris sebelumnya dikurangi dari state
 * perencanaan agar satu lot/bin tidak dialokasikan dua kali dalam wave yang sama.
 *
 * Semua aritmetika memakai BCMath skala 4 (kolom tugas decimal(18,4)); tidak ada cast float.
 */
class PlanWarehousePickTasksService
{
    private const SCALE = 4;

    private const LOT_SCALE = 2;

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
     * Membuat tugas picking untuk seluruh baris DeliveryOrder pada wave.
     *
     * @param  list<int>  $deliveryOrderIds
     */
    public function execute(WarehousePickWave $wave, array $deliveryOrderIds): void
    {
        $this->lotState = [];
        $this->binState = [];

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

        $rows = [];

        foreach ($orders as $order) {
            foreach ($order->items as $item) {
                $remaining = $this->remainingQuantity($item);

                if (bccomp($remaining, self::ZERO, self::SCALE) <= 0) {
                    continue;
                }

                foreach ($this->allocateItem($wave, $item, $bins, $remaining) as $row) {
                    $rows[] = $row;
                }
            }
        }

        if ($rows === []) {
            throw ApiErrorException::translated(422, 'wms.pick_wave_empty', 'wms_api.pick_wave_empty');
        }

        usort($rows, fn (array $left, array $right): int => [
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

        foreach ($rows as $row) {
            WarehousePickTask::query()->create([
                'company_id' => $wave->company_id,
                'warehouse_pick_wave_id' => $wave->id,
                'delivery_order_id' => $row['delivery_order_id'],
                'delivery_order_item_id' => $row['delivery_order_item_id'],
                'product_id' => $row['product_id'],
                'product_lot_id' => $row['product_lot_id'],
                'source_bin_id' => $row['source_bin_id'],
                'target_staging_bin_id' => $wave->staging_bin_id,
                'pick_sequence' => $row['pick_sequence'],
                'requested_qty' => $row['requested_qty'],
                'picked_qty' => self::ZERO,
                'status' => WarehousePickTask::STATUS_PENDING,
            ]);
        }
    }

    private function remainingQuantity(DeliveryOrderItem $item): string
    {
        $ordered = $this->amount($item->quantity_ordered, self::LOT_SCALE);
        $delivered = $this->amount($item->quantity_delivered, self::LOT_SCALE);

        return bcsub($ordered, $delivered, self::SCALE);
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
     *     requested_qty: string
     * }>
     */
    private function allocateItem(
        WarehousePickWave $wave,
        DeliveryOrderItem $item,
        Collection $bins,
        string $remaining,
    ): array {
        $product = $item->product;

        if (! $product->requiresTracking()) {
            return $this->taskRows(
                $item,
                $product,
                null,
                $bins,
                $this->binRows((int) $wave->warehouse_id, (int) $product->id, null),
                $remaining,
            );
        }

        return $this->allocateTrackedItem($wave, $item, $product, $bins, $remaining);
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

        foreach ($this->lotStateFor((int) $wave->warehouse_id, $product) as $index => $state) {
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
                    $this->binRows((int) $wave->warehouse_id, (int) $product->id, (int) $state['lot']->id),
                    $take,
                ),
            ];

            $this->lotState[(int) $product->id][$index]['remaining'] = bcsub($available, $take, self::SCALE);
            $remaining = bcsub($remaining, $take, self::SCALE);
        }

        if (bccomp($remaining, self::ZERO, self::SCALE) > 0) {
            throw ApiErrorException::translated(
                422,
                'wms.pick_wave_insufficient_stock',
                'wms_api.pick_wave_insufficient_stock',
            );
        }

        return $rows;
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
            'requested_qty' => bcadd($quantity, '0', self::SCALE),
        ];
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
     *
     * @return list<array{lot: ProductLot, remaining: string}>
     */
    private function lotStateFor(int $warehouseId, Product $product): array
    {
        $productId = (int) $product->id;

        if (isset($this->lotState[$productId])) {
            return $this->lotState[$productId];
        }

        $this->lotState[$productId] = $this->pickingLots($warehouseId, $productId, $product)
            ->map(fn (ProductLot $lot): array => [
                'lot' => $lot,
                'remaining' => $this->amount($lot->availableQuantity(), self::LOT_SCALE),
            ])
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
     * produk tanpa lot memakai kuantitas movement langsung. State disimpan agar
     * alokasi baris berikutnya tidak memakai saldo bin yang sama.
     *
     * @return array<int, string> bin_id => kuantitas (>= 0)
     */
    private function binRows(int $warehouseId, int $productId, ?int $lotId): array
    {
        $binKey = $this->binKey($productId, $lotId);

        if (isset($this->binState[$binKey])) {
            return $this->binState[$binKey];
        }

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

        $availability = [];

        foreach ($query->get() as $row) {
            $quantity = $this->amount($row->qty, self::SCALE);

            if (bccomp($quantity, self::ZERO, self::SCALE) > 0) {
                $availability[(int) $row->bin_id] = $quantity;
            }
        }

        $this->binState[$binKey] = $availability;

        return $availability;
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

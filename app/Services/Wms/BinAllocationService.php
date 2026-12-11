<?php

namespace App\Services\Wms;

use App\Actions\Wms\RecommendPutawayBinsAction;
use App\Exceptions\ApiErrorException;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Alokasi bin pada GoodsReceipt (putaway) dan DeliveryOrder (picking) — T5C1-PR3 (#1311).
 *
 * Aditif di atas `stock_movements.warehouse_id`: bin `null` berarti posting level gudang dan
 * seluruh alur lama berjalan tanpa perubahan. Saat bin diberikan eksplisit atau diminta lewat
 * `auto_allocate_bin`, bin wajib berada di gudang & perusahaan dokumen, mendukung arah
 * putaway/picking, dan (untuk DO keluar) memiliki saldo bin yang cukup.
 *
 * Semua kuantitas dihitung murni dengan BCMath; agregasi SQL hanya menjumlahkan kolom DECIMAL
 * yang eksak lalu dikurangkan lewat BCMath.
 */
class BinAllocationService
{
    private const SCALE = 2;

    private const LOT_SCALE = 4;

    private const ZERO = '0.00';

    public function __construct(
        private readonly RecommendPutawayBinsAction $putawayRecommendations,
    ) {}

    /**
     * Bin putaway untuk baris GR: validasi eksplisit, atau rekomendasi directed putaway bila diminta.
     */
    public function resolvePutawayBin(
        int $warehouseId,
        ?int $companyId,
        Product $product,
        string $quantity,
        ?int $binId,
        bool $autoAllocate,
    ): ?int {
        $companyId = $this->resolveCompanyId($companyId, $warehouseId);

        if ($binId !== null) {
            $this->assertPutawayBinUsable($binId, $warehouseId, $companyId);

            return $binId;
        }

        if (! $autoAllocate) {
            return null;
        }

        $warehouse = Warehouse::query()->findOrFail($warehouseId);

        if ($companyId === null) {
            throw $this->scopeMismatch();
        }

        $recommendations = $this->putawayRecommendations->execute(
            $companyId,
            $warehouse,
            $product,
            $quantity,
        );

        return (int) $recommendations[0]['bin']->id;
    }

    /**
     * Bin picking untuk baris DO: validasi eksplisit, atau pilih bin FIFO/FEFO bila diminta.
     */
    public function resolvePickingBin(
        int $warehouseId,
        ?int $companyId,
        Product $product,
        string $quantity,
        ?int $binId,
        bool $autoAllocate,
    ): ?int {
        $companyId = $this->resolveCompanyId($companyId, $warehouseId);

        if ($binId !== null) {
            $this->assertPickingBinUsable($binId, $warehouseId, $companyId);

            return $binId;
        }

        if (! $autoAllocate) {
            return null;
        }

        return $this->selectPickingBin($warehouseId, $companyId, $product, $quantity);
    }

    /**
     * Bin putaway masih aktif dan mengizinkan putaway pada gudang & perusahaan dokumen.
     */
    public function assertPutawayBinUsable(int $binId, int $warehouseId, ?int $companyId): void
    {
        $bin = $this->findBin($binId, $warehouseId, $companyId);

        if (! $bin->is_active || ! $bin->is_putaway_allowed) {
            throw ApiErrorException::translated(422, 'wms.bin_putaway_forbidden', 'wms_api.bin_putaway_forbidden');
        }
    }

    /**
     * Bin picking masih aktif dan mengizinkan picking pada gudang & perusahaan dokumen.
     */
    public function assertPickingBinUsable(int $binId, int $warehouseId, ?int $companyId): void
    {
        $bin = $this->findBin($binId, $warehouseId, $companyId);

        if (! $bin->is_active || ! $bin->is_pickable) {
            throw ApiErrorException::translated(422, 'wms.bin_pick_forbidden', 'wms_api.bin_pick_forbidden');
        }
    }

    /**
     * Saldo bin per produk = SUM(quantity_in) - SUM(quantity_out) pada bin tersebut.
     * Baris movement di bin dikunci berurutan (current read) agar dua posting keluar bersamaan
     * tidak sama-sama lolos, selaras dengan assertNoNegativeStock level gudang.
     *
     * @param  list<array{0:int,1:int,2:int,3:string|int|float}>  $outflows  [product_id, warehouse_id, warehouse_bin_id, quantity]
     */
    public function assertBinStockSufficient(array $outflows): void
    {
        $required = [];

        foreach ($outflows as [$productId, $warehouseId, $binId, $quantity]) {
            $quantity = $this->decimal($quantity);

            if (bccomp($quantity, self::ZERO, self::SCALE) <= 0) {
                continue;
            }

            $key = $productId . ':' . $warehouseId . ':' . $binId;
            $required[$key] = bcadd($required[$key] ?? self::ZERO, $quantity, self::SCALE);
        }

        uksort($required, static function (string $left, string $right): int {
            $a = array_map('intval', explode(':', $left));
            $b = array_map('intval', explode(':', $right));

            return $a <=> $b;
        });

        $this->lockBins(array_map(
            static fn (string $key): int => (int) explode(':', $key)[2],
            array_keys($required),
        ));

        foreach ($required as $key => $quantity) {
            [$productId, $warehouseId, $binId] = array_map('intval', explode(':', $key));

            $available = $this->lockedBinBalance($productId, $warehouseId, $binId);

            if (bccomp($available, $quantity, self::SCALE) < 0) {
                $this->throwBinInsufficient($binId, $productId, $available, $quantity);
            }
        }
    }

    /**
     * Validasi setelah pembalik ditulis: saldo bin tidak boleh menjadi negatif.
     *
     * @param  list<array{0:int,1:int,2:int}>  $scopes  [product_id, warehouse_id, warehouse_bin_id]
     */
    public function assertBinsNotNegative(array $scopes): void
    {
        $checked = [];

        foreach ($scopes as [$productId, $warehouseId, $binId]) {
            $key = $productId . ':' . $warehouseId . ':' . $binId;

            if (isset($checked[$key])) {
                continue;
            }

            $checked[$key] = true;
        }

        // Kunci baris bin dalam urutan id agar dua posting bersamaan terserialisasi tanpa deadlock.
        $binIds = array_values(array_unique(array_map(
            static fn (array $scope): int => (int) $scope[2],
            $scopes,
        )));

        $this->lockBins($binIds);

        foreach (array_keys($checked) as $key) {
            [$productId, $warehouseId, $binId] = array_map('intval', explode(':', (string) $key));

            // Current read (SELECT ... FOR UPDATE) supaya REPEATABLE READ tidak memakai snapshot
            // lama yang tidak melihat movement dari transaksi lain yang baru commit.
            $available = $this->lockedBinBalance($productId, $warehouseId, $binId);

            if (bccomp($available, self::ZERO, self::SCALE) < 0) {
                $this->throwBinInsufficient($binId, $productId, $available, self::ZERO);
            }
        }
    }

    /**
     * Kunci baris `warehouse_bins` berurutan id. Dipakai oleh jalur validasi pra- dan pasca-posting
     * dengan urutan identik agar tidak terjadi deadlock AB-BA antar transaksi konkuren.
     *
     * @param  list<int>  $binIds
     */
    private function lockBins(array $binIds): void
    {
        if ($binIds === []) {
            return;
        }

        WarehouseBin::query()->whereIn('id', $binIds)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /**
     * Pilih bin dengan saldo cukup: FEFO memakai expiry lot terdekat yang masih tersisa di bin,
     * FIFO memakai inbound movement tertua; `pick_sequence`, `code`, `id` menjadi tie-break.
     */
    private function selectPickingBin(int $warehouseId, ?int $companyId, Product $product, string $quantity): int
    {
        $quantity = $this->decimal($quantity);

        $bins = WarehouseBin::query()
            ->where('warehouse_id', $warehouseId)
            ->when($companyId !== null, fn ($query) => $query->where('company_id', $companyId))
            ->where('is_active', true)
            ->where('is_pickable', true)
            ->whereHas('zone', fn ($zone) => $zone->where('is_active', true))
            ->where(fn ($rack) => $rack
                ->whereNull('warehouse_rack_id')
                ->orWhereHas('rack', fn ($inner) => $inner->where('is_active', true)))
            ->orderBy('pick_sequence')
            ->orderBy('code')
            ->orderBy('id')
            ->get();

        $binIds = $bins->map(static fn (WarehouseBin $bin): int => (int) $bin->id)->all();
        $net = $this->binNetQuantities($warehouseId, (int) $product->id, $binIds);

        /** @var Collection<int, WarehouseBin> $eligible */
        $eligible = $bins
            ->filter(fn (WarehouseBin $bin): bool => bccomp(
                $net[(int) $bin->id] ?? self::ZERO,
                $quantity,
                self::SCALE,
            ) >= 0)
            ->values();

        if ($eligible->isEmpty()) {
            $this->throwBinInsufficient(null, (int) $product->id, self::ZERO, $quantity);
        }

        $eligibleIds = $eligible->map(static fn (WarehouseBin $bin): int => (int) $bin->id)->all();

        $sorted = $product->picking_strategy === Product::PICKING_FEFO
            ? $this->sortByNearestExpiry($eligible, $this->earliestLotExpiryByBin($warehouseId, (int) $product->id, $eligibleIds))
            : $this->sortByOldestInbound($eligible, $this->earliestInboundByBin($warehouseId, (int) $product->id, $eligibleIds));

        return (int) $sorted->first()->id;
    }

    /**
     * @param  Collection<int, WarehouseBin>  $bins
     * @param  array<int, string>  $expiryByBin
     * @return Collection<int, WarehouseBin>
     */
    private function sortByNearestExpiry(Collection $bins, array $expiryByBin): Collection
    {
        return $bins->sort(function (WarehouseBin $left, WarehouseBin $right) use ($expiryByBin): int {
            $leftExpiry = $expiryByBin[(int) $left->id] ?? null;
            $rightExpiry = $expiryByBin[(int) $right->id] ?? null;

            $leftNull = $leftExpiry === null ? 1 : 0;
            $rightNull = $rightExpiry === null ? 1 : 0;

            if ($leftNull !== $rightNull) {
                return $leftNull <=> $rightNull;
            }

            if ($leftExpiry !== null && $rightExpiry !== null && ($compare = strcmp($leftExpiry, $rightExpiry)) !== 0) {
                return $compare;
            }

            return $this->compareBinSequence($left, $right);
        })->values();
    }

    /**
     * @param  Collection<int, WarehouseBin>  $bins
     * @param  array<int, string>  $movedAtByBin
     * @return Collection<int, WarehouseBin>
     */
    private function sortByOldestInbound(Collection $bins, array $movedAtByBin): Collection
    {
        return $bins->sort(function (WarehouseBin $left, WarehouseBin $right) use ($movedAtByBin): int {
            $leftMovedAt = $movedAtByBin[(int) $left->id] ?? null;
            $rightMovedAt = $movedAtByBin[(int) $right->id] ?? null;

            $leftNull = $leftMovedAt === null ? 1 : 0;
            $rightNull = $rightMovedAt === null ? 1 : 0;

            if ($leftNull !== $rightNull) {
                return $leftNull <=> $rightNull;
            }

            if ($leftMovedAt !== null && $rightMovedAt !== null && ($compare = strcmp($leftMovedAt, $rightMovedAt)) !== 0) {
                return $compare;
            }

            return $this->compareBinSequence($left, $right);
        })->values();
    }

    private function compareBinSequence(WarehouseBin $left, WarehouseBin $right): int
    {
        return $left->pick_sequence <=> $right->pick_sequence
            ?: strcmp((string) $left->code, (string) $right->code)
            ?: $left->id <=> $right->id;
    }

    /**
     * Expiry terdekat per bin dari lot yang benar-benar masih tersisa di bin (net > 0).
     *
     * @param  list<int>  $binIds
     * @return array<int, string>
     */
    private function earliestLotExpiryByBin(int $warehouseId, int $productId, array $binIds): array
    {
        if ($binIds === []) {
            return [];
        }

        $rows = DB::table('stock_movements')
            ->join('stock_movement_lots', 'stock_movement_lots.stock_movement_id', '=', 'stock_movements.id')
            ->join('product_lots', 'product_lots.id', '=', 'stock_movement_lots.product_lot_id')
            ->where('stock_movements.warehouse_id', $warehouseId)
            ->where('stock_movements.product_id', $productId)
            ->whereIn('stock_movements.warehouse_bin_id', $binIds)
            // FEFO hanya boleh memeringkat lot aktif yang belum kedaluwarsa (selaras pickingQuery).
            ->where('product_lots.status', ProductLot::STATUS_ACTIVE)
            ->where(fn ($query) => $query
                ->whereNull('product_lots.expiry_date')
                ->orWhere('product_lots.expiry_date', '>=', now()->toDateString()))
            ->select([
                'stock_movements.warehouse_bin_id',
                'product_lots.id as lot_id',
                'product_lots.expiry_date',
                'stock_movements.quantity_out',
                'stock_movement_lots.quantity',
            ])
            ->get();

        $expiryByLot = [];
        $netByBinLot = [];

        foreach ($rows as $row) {
            $binId = (int) $row->warehouse_bin_id;
            $lotId = (int) $row->lot_id;
            $quantity = $this->decimal($row->quantity, self::LOT_SCALE);
            $signed = bccomp($this->decimal($row->quantity_out, self::LOT_SCALE), '0', self::LOT_SCALE) > 0
                ? bcsub('0', $quantity, self::LOT_SCALE)
                : $quantity;

            $expiryByLot[$lotId] = $row->expiry_date !== null ? (string) $row->expiry_date : null;
            $netByBinLot[$binId][$lotId] = bcadd($netByBinLot[$binId][$lotId] ?? '0', $signed, self::LOT_SCALE);
        }

        $earliest = [];

        foreach ($netByBinLot as $binId => $lots) {
            foreach ($lots as $lotId => $net) {
                if (bccomp($net, '0', self::LOT_SCALE) <= 0) {
                    continue;
                }

                $expiry = $expiryByLot[$lotId] ?? null;

                // Lot tanpa expiry_date (non-expiring) tidak boleh menang FEFO: abaikan dari map
                // expiry terdekat agar bin yang hanya berisi lot non-expiring mendapat `null`
                // (diurutkan SETELAH bin berlot bertanggal oleh sortByNearestExpiry).
                if ($expiry === null || $expiry === '') {
                    continue;
                }

                if (! isset($earliest[$binId]) || strcmp($expiry, $earliest[$binId]) < 0) {
                    $earliest[$binId] = $expiry;
                }
            }
        }

        return $earliest;
    }

    /**
     * Waktu inbound tertua per bin (dasar FIFO).
     *
     * @param  list<int>  $binIds
     * @return array<int, string>
     */
    private function earliestInboundByBin(int $warehouseId, int $productId, array $binIds): array
    {
        if ($binIds === []) {
            return [];
        }

        $rows = DB::table('stock_movements')
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->whereIn('warehouse_bin_id', $binIds)
            ->where('quantity_in', '>', 0)
            ->selectRaw('warehouse_bin_id, MIN(moved_at) AS first_moved_at')
            ->groupBy('warehouse_bin_id')
            ->get();

        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row->warehouse_bin_id] = (string) $row->first_moved_at;
        }

        return $map;
    }

    /**
     * @param  list<int>  $binIds
     * @return array<int, string>
     */
    private function binNetQuantities(int $warehouseId, int $productId, array $binIds): array
    {
        if ($binIds === []) {
            return [];
        }

        $rows = DB::table('stock_movements')
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->whereIn('warehouse_bin_id', $binIds)
            ->selectRaw('warehouse_bin_id, SUM(quantity_in) AS total_in, SUM(quantity_out) AS total_out')
            ->groupBy('warehouse_bin_id')
            ->get();

        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row->warehouse_bin_id] = bcsub(
                $this->decimal($row->total_in),
                $this->decimal($row->total_out),
                self::SCALE,
            );
        }

        return $map;
    }

    /**
     * Saldo bin dengan baris movement terkunci (current read) agar serialisasi posting konsisten.
     */
    private function lockedBinBalance(int $productId, int $warehouseId, int $binId): string
    {
        $movements = StockMovement::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->where('warehouse_bin_id', $binId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'quantity_in', 'quantity_out']);

        $balance = self::ZERO;

        foreach ($movements as $movement) {
            $balance = bcadd($balance, (string) $movement->quantity_in, self::SCALE);
            $balance = bcsub($balance, (string) $movement->quantity_out, self::SCALE);
        }

        return $balance;
    }

    private function findBin(int $binId, int $warehouseId, ?int $companyId): WarehouseBin
    {
        // Legacy gudang tanpa `company_id`: resolusi ke perusahaan default agar bin perusahaan lain
        // tidak pernah cocok saat pemanggil mengirim `companyId` null.
        $companyId = $this->resolveCompanyId($companyId, $warehouseId);

        $bin = WarehouseBin::query()
            ->whereKey($binId)
            ->where('warehouse_id', $warehouseId)
            ->when($companyId !== null, fn ($query) => $query->where('company_id', $companyId))
            ->whereHas('zone', fn ($zone) => $zone->where('is_active', true))
            ->where(fn ($rack) => $rack
                ->whereNull('warehouse_rack_id')
                ->orWhereHas('rack', fn ($inner) => $inner->where('is_active', true)))
            ->first();

        if ($bin === null) {
            throw $this->scopeMismatch();
        }

        return $bin;
    }

    private function resolveCompanyId(?int $companyId, int $warehouseId): ?int
    {
        return $companyId
            ?? StockMovement::companyIdFromWarehouse($warehouseId)
            ?? StockMovement::defaultCompanyId();
    }

    private function throwBinInsufficient(?int $binId, int $productId, string $available, string $required): never
    {
        $binLabel = '-';

        if ($binId !== null) {
            $binCode = WarehouseBin::query()->whereKey($binId)->value('code');
            $binLabel = $binCode !== null ? (string) $binCode : '#' . $binId;
        }

        $productName = Product::query()->whereKey($productId)->value('name');

        throw ApiErrorException::translated(422, 'wms.bin_insufficient', 'wms_api.bin_insufficient', [
            'bin' => $binLabel,
            'product' => $productName ?? '#' . $productId,
            'available' => $available,
            'required' => $required,
        ]);
    }

    private function scopeMismatch(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'wms.bin_scope_mismatch', 'wms_api.bin_scope_mismatch');
    }

    private function decimal(mixed $value, int $scale = self::SCALE): string
    {
        if ($value === null || $value === '') {
            return bcadd('0', '0', $scale);
        }

        return bcadd((string) $value, '0', $scale);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\SalesOrderItem;
use App\Models\StockReservation;
use App\Services\Manufacturing\MrpDemandReader;
use App\Support\Accounting\BcMath;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Kekurangan stok baris pesanan penjualan (#2261), selalu diturunkan dan tidak pernah disimpan.
 *
 * kekurangan = jumlah pesanan - (dipesan - dilepas) - terkirim tanpa reservasi, dalam satuan stok dan tidak pernah negatif.
 *
 * Bagian ketiga adalah barang yang dikirim dari gudang lain atau di atas reservasinya: `delivered_quantity` naik, tetapi
 * `fulfilled_qty` tidak. Tanpa itu, barang yang sudah sampai ke pelanggan masih tampak kurang.
 *
 * Rumus PHP (`forItem`) dan SQL (`openLines`) harus selalu sama.
 */
class SalesOrderShortageReader
{
    /** Sama dengan pesanan terbuka di MRP, supaya kedua angka menghitung pesanan yang sama. */
    private const OPEN_STATUSES = MrpDemandReader::OPEN_SALES_ORDER_STATUSES;

    private const SCALE = 2;

    public function __construct(private readonly CompanyScopeResolver $companies) {}

    /**
     * Hanya reservasi aktif dan belum kedaluwarsa di gudang baris ini yang dihitung. Baris yang punya reservasi
     * kedaluwarsa tidak masuk `openLines`, jadi kekurangannya juga nol di sini.
     *
     * @param  iterable<int, StockReservation>  $reservations  seluruh reservasi milik baris ini
     */
    public function forItem(string $orderStatus, SalesOrderItem $item, iterable $reservations, ?int $defaultWarehouseId = null): string
    {
        if (! in_array($orderStatus, self::OPEN_STATUSES, true) || $item->product_id === null || ! $item->isStockable()) {
            return '0.00';
        }

        $warehouseId = $item->warehouse_id ?? $defaultWarehouseId ?? $item->salesOrder->default_warehouse_id;

        if ($warehouseId === null || (int) $warehouseId <= 0) {
            return '0.00';
        }

        $warehouseId = (int) $warehouseId;
        $reserved = '0.00';
        $fulfilled = '0.00';
        $lapsed = false;

        foreach ($reservations as $reservation) {
            if ($reservation->hasLapsed()) {
                $lapsed = true;
            }

            if (! in_array($reservation->status, StockReservation::HOLDING_STATUSES, true)
                || (int) $reservation->warehouse_id !== $warehouseId) {
                continue;
            }

            $reserved = bcadd($reserved, bcsub((string) $reservation->reserved_qty, (string) $reservation->released_qty, self::SCALE), self::SCALE);
            $fulfilled = bcadd($fulfilled, (string) $reservation->fulfilled_qty, self::SCALE);
        }

        if ($lapsed) {
            return '0.00';
        }

        $unreservedDelivery = $this->notNegative(bcsub($item->toStockQuantity((string) $item->delivered_quantity), $fulfilled, self::SCALE));
        $covered = bcadd($reserved, $unreservedDelivery, self::SCALE);

        return $this->notNegative(bcsub($item->toStockQuantity((string) $item->quantity), $covered, self::SCALE));
    }

    /**
     * Kekurangan dalam satuan dokumen, dibulatkan ke atas ke 2 desimal agar sisa kecil tidak tampil sebagai nol.
     */
    public function inDocumentUnit(SalesOrderItem $item, string $shortage): string
    {
        if ($item->usesStockUnit()) {
            return bcadd($shortage, '0', self::SCALE);
        }

        $exact = bcdiv($shortage, $item->conversionFactor(), 8);
        $rounded = BcMath::round($exact, self::SCALE);
        $rounded = bccomp($rounded, $exact, 8) < 0 ? bcadd($rounded, '0.01', self::SCALE) : $rounded;

        return bccomp($rounded, (string) $item->quantity, self::SCALE) > 0 ? (string) $item->quantity : $rounded;
    }

    /**
     * Baris yang masih kurang dan boleh diisi otomatis, urut giliran: `confirmed_at`, id pesanan, id baris.
     *
     * Baris yang reservasinya pernah kedaluwarsa dilewati. Bila ikut diisi, pesanan itu langsung mengambil kembali stok
     * yang baru saja dilepasnya.
     *
     * @param  list<array{0: int, 1: int}>|null  $pairs  [product_id, warehouse_id]; null = semua
     * @return Collection<int, array{sales_order_id: int, product_id: int, warehouse_id: int, company_id: int|null, shortage: string}>
     */
    public function openLines(?array $pairs = null, ?int $companyId = null): Collection
    {
        if ($pairs === []) {
            return new Collection;
        }

        $warehouse = 'COALESCE(soi.warehouse_id, so.default_warehouse_id)';
        $factor = '(CASE WHEN soi.conversion_factor > 0 THEN soi.conversion_factor ELSE 1 END)';
        $statuses = "'" . implode("', '", StockReservation::HOLDING_STATUSES) . "'";
        $reservations = "FROM stock_reservations r WHERE r.sales_order_item_id = soi.id AND r.status IN ({$statuses}) AND r.warehouse_id = {$warehouse}";
        $shortage = "ROUND(soi.quantity * {$factor}, 2)"
            . " - (SELECT COALESCE(SUM(r.reserved_qty - r.released_qty), 0) {$reservations})"
            . " - GREATEST(ROUND(soi.delivered_quantity * {$factor}, 2) - (SELECT COALESCE(SUM(r.fulfilled_qty), 0) {$reservations}), 0)";
        $defaultCompanyId = $this->companies->defaultCompanyId();

        return DB::table('sales_order_items as soi')
            ->join('sales_orders as so', 'so.id', '=', 'soi.sales_order_id')
            ->join('products as p', 'p.id', '=', 'soi.product_id')
            ->join('warehouses as w', 'w.id', '=', DB::raw($warehouse))
            ->leftJoin('branches as b', 'b.id', '=', 'w.branch_id')
            ->whereIn('so.status', self::OPEN_STATUSES)
            ->where('soi.item_type', SalesOrderItem::ITEM_TYPE_STOCKABLE)
            ->where('p.type', '!=', 'service')
            ->whereRaw('COALESCE(so.company_id, ?) = COALESCE(w.company_id, b.company_id, ?)', [$defaultCompanyId, $defaultCompanyId])
            ->when($companyId !== null, fn (QueryBuilder $query) => $query
                ->whereRaw('COALESCE(so.company_id, ?) = ?', [$defaultCompanyId, $companyId]))
            ->when($pairs !== null, function (QueryBuilder $query) use ($pairs): void {
                $this->scopeCandidatePairs($query, $pairs ?? []);
            })
            ->whereNotExists(fn ($query) => $query
                ->selectRaw('1')
                ->from('stock_reservations as lapsed')
                ->whereColumn('lapsed.sales_order_item_id', 'soi.id')
                ->where(fn ($inner) => $inner
                    ->where('lapsed.status', StockReservation::STATUS_EXPIRED)
                    ->orWhere('lapsed.expires_at', '<=', Carbon::now())))
            ->whereRaw("{$shortage} > 0")
            ->orderByRaw('so.confirmed_at IS NULL')
            ->orderBy('so.confirmed_at')
            ->orderBy('so.id')
            ->orderBy('soi.id')
            ->selectRaw("so.id AS sales_order_id, soi.product_id, {$warehouse} AS warehouse_id, COALESCE(so.company_id, w.company_id, b.company_id, ?) AS company_id, {$shortage} AS shortage", [$defaultCompanyId])
            ->get()
            ->map(fn (object $row): array => [
                'sales_order_id' => (int) $row->sales_order_id,
                'product_id' => (int) $row->product_id,
                'warehouse_id' => (int) $row->warehouse_id,
                'company_id' => $row->company_id !== null ? (int) $row->company_id : null,
                'shortage' => bcadd((string) $row->shortage, '0', self::SCALE),
            ]);
    }

    /**
     * Pemeriksaan murah sebelum `openLines`: satu baris kandidat terbuka sudah cukup, tanpa subquery maupun sort.
     *
     * @param  list<array{0: int, 1: int}>|null  $pairs  [product_id, warehouse_id]; null = semua
     */
    public function hasOpenCandidates(?array $pairs): bool
    {
        if ($pairs === []) {
            return false;
        }

        $query = DB::table('sales_order_items as soi')
            ->join('sales_orders as so', 'so.id', '=', 'soi.sales_order_id')
            ->whereIn('so.status', self::OPEN_STATUSES)
            ->where('soi.item_type', SalesOrderItem::ITEM_TYPE_STOCKABLE);

        if ($pairs !== null) {
            $this->scopeCandidatePairs($query, $pairs);
        }

        return $query->first(['soi.id']) !== null;
    }

    /**
     * @param  list<array{0: int, 1: int}>|null  $pairs
     * @return list<array{0: int, 1: int}>
     */
    public function waitingPairs(?array $pairs = null): array
    {
        return array_map(
            static fn (array $target): array => [$target['product_id'], $target['warehouse_id']],
            $this->waitingTargets($pairs),
        );
    }

    /**
     * @param  list<array{0: int, 1: int}>|null  $pairs
     * @return list<array{product_id: int, warehouse_id: int, company_id: int|null}>
     */
    public function waitingTargets(?array $pairs = null): array
    {
        if (! $this->hasOpenCandidates($pairs)) {
            return [];
        }

        return $this->openLines($pairs)
            ->map(fn (array $line): array => [
                'product_id' => $line['product_id'],
                'warehouse_id' => $line['warehouse_id'],
                'company_id' => $line['company_id'],
            ])
            ->unique(fn (array $target): string => $target['product_id'] . ':' . $target['warehouse_id'] . ':' . ($target['company_id'] ?? 'none'))
            ->values()
            ->all();
    }

    /**
     * Saring ke pasangan persis (produk, gudang) tanpa `COALESCE` di sisi kolom agar indeks tetap terpakai.
     *
     * @param  list<array{0: int, 1: int}>  $pairs
     */
    private function scopeCandidatePairs(QueryBuilder $query, array $pairs): void
    {
        $unique = [];

        foreach ($pairs as [$productId, $warehouseId]) {
            $unique[((int) $productId) . ':' . ((int) $warehouseId)] = [(int) $productId, (int) $warehouseId];
        }

        $query->where(function (QueryBuilder $inner) use ($unique): void {
            foreach ($unique as [$productId, $warehouseId]) {
                $inner->orWhere(function (QueryBuilder $pair) use ($productId, $warehouseId): void {
                    $pair->where('soi.product_id', $productId)
                        ->where(function (QueryBuilder $warehouse) use ($warehouseId): void {
                            $warehouse->where('soi.warehouse_id', $warehouseId)
                                ->orWhere(fn (QueryBuilder $fallback) => $fallback
                                    ->whereNull('soi.warehouse_id')
                                    ->where('so.default_warehouse_id', $warehouseId));
                        });
                });
            }
        });
    }

    private function notNegative(string $value): string
    {
        return bccomp($value, '0', self::SCALE) > 0 ? $value : '0.00';
    }
}

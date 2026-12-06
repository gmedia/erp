<?php

namespace App\Actions\Wms;

use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\User;
use App\Models\WarehouseReorderPoint;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Peringatan ATP rendah per titik pemesanan ulang (T2B-PR5, #1000).
 *
 * - Saldo fisik = `balance_after` baris movement terakhir per (gudang, produk)
 *   (`moved_at DESC, id DESC`), sama dengan StockReservationService::physicalBalance.
 * - Reservasi aktif = sum(reserved - fulfilled - released) untuk status yang menahan
 *   dan belum kedaluwarsa, sama dengan StockReservationService::heldQuantity.
 * - Kedua nilai dibaca secara batch (dua query tetap), tidak per baris (tanpa N+1).
 * - Hitungan memakai bcmath skala 4.
 */
class CheckReorderPointsAction
{
    private const SCALE = 4;

    public function __construct(
        private readonly BranchScopeResolver $branchScope,
    ) {}

    /**
     * Peringatan low-stock terurut ATP terkecil lalu id titik (deterministik).
     *
     * @param  array{branch_id?: int|null, warehouse_id?: int|null, product_id?: int|null, search?: string|null}  $filters
     * @return list<array<string, mixed>>
     */
    public function execute(User $user, array $filters = []): array
    {
        $alerts = $this->evaluatePoints($this->reorderPointsQuery($user, $filters)->get())
            ->filter(fn (array $row): bool => $row['low_stock'])
            ->values()
            ->all();

        usort($alerts, function (array $a, array $b): int {
            $byAtp = bccomp($a['available_to_promise'], $b['available_to_promise'], self::SCALE);

            return $byAtp !== 0 ? $byAtp : $a['reorder_point_id'] <=> $b['reorder_point_id'];
        });

        return $alerts;
    }

    /**
     * Evaluasi ATP untuk kumpulan titik tertentu (tanpa filter low-stock), dibaca batch.
     *
     * @param  Collection<int, WarehouseReorderPoint>  $points
     * @return Collection<int, array<string, mixed>> diindeks berdasarkan id titik
     */
    public function evaluatePoints(Collection $points): Collection
    {
        if ($points->isEmpty()) {
            return new Collection;
        }

        $pairs = $points->map(fn (WarehouseReorderPoint $point): array => [
            'warehouse_id' => (int) $point->warehouse_id,
            'product_id' => (int) $point->product_id,
        ])->unique(fn (array $pair): string => $pair['warehouse_id'] . ':' . $pair['product_id'])
            ->values();

        $balances = $this->physicalBalances($pairs);
        $holds = $this->activeHolds($pairs);

        return $points
            ->mapWithKeys(fn (WarehouseReorderPoint $point): array => [
                (int) $point->id => $this->evaluate($point, $balances, $holds),
            ]);
    }

    /**
     * @param  array{branch_id?: int|null, warehouse_id?: int|null, product_id?: int|null, search?: string|null}  $filters
     * @return Builder<WarehouseReorderPoint>
     */
    public function reorderPointsQuery(User $user, array $filters = []): Builder
    {
        $scopedBranchId = $this->branchScope->resolve($user, $filters['branch_id'] ?? null);

        $query = WarehouseReorderPoint::query()
            ->active()
            ->with(['branch', 'warehouse', 'product.unit', 'preferredSupplier'])
            ->orderBy('id');

        $this->applyBranchScope($query, $scopedBranchId);

        if (! empty($filters['warehouse_id'])) {
            $query->where('warehouse_id', (int) $filters['warehouse_id']);
        }

        if (! empty($filters['product_id'])) {
            $query->where('product_id', (int) $filters['product_id']);
        }

        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';

            $query->where(function (Builder $inner) use ($like): void {
                $inner->whereHas('product', fn (Builder $q) => $q->where('name', 'like', $like)->orWhere('code', 'like', $like))
                    ->orWhereHas('warehouse', fn (Builder $q) => $q->where('name', 'like', $like)->orWhere('code', 'like', $like))
                    ->orWhereHas('preferredSupplier', fn (Builder $q) => $q->where('name', 'like', $like));
            });
        }

        return $query;
    }

    /**
     * @param  Builder<WarehouseReorderPoint>  $query
     */
    private function applyBranchScope(Builder $query, ?int $branchId): void
    {
        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }
    }

    /**
     * Saldo fisik terakhir per pasangan (gudang, produk), dibaca dalam satu query.
     *
     * @param  Collection<int, array{warehouse_id: int, product_id: int}>  $pairs
     * @return array<string, string>
     */
    private function physicalBalances(Collection $pairs): array
    {
        $productIds = $pairs->pluck('product_id')->unique()->values()->all();
        $warehouseIds = $pairs->pluck('warehouse_id')->unique()->values()->all();

        $balances = [];

        $rows = StockMovement::query()
            ->from('stock_movements as sm_latest')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('stock_movements as sm_newer')
                    ->whereColumn('sm_newer.product_id', 'sm_latest.product_id')
                    ->whereColumn('sm_newer.warehouse_id', 'sm_latest.warehouse_id')
                    ->where(function ($inner): void {
                        $inner->whereColumn('sm_newer.moved_at', '>', 'sm_latest.moved_at')
                            ->orWhere(function ($tie): void {
                                $tie->whereColumn('sm_newer.moved_at', '=', 'sm_latest.moved_at')
                                    ->whereColumn('sm_newer.id', '>', 'sm_latest.id');
                            });
                    });
            })
            ->whereIn('sm_latest.product_id', $productIds)
            ->whereIn('sm_latest.warehouse_id', $warehouseIds)
            ->get(['sm_latest.warehouse_id', 'sm_latest.product_id', 'sm_latest.balance_after']);

        foreach ($rows as $row) {
            $balances[$this->key((int) $row->warehouse_id, (int) $row->product_id)] = bcadd((string) $row->balance_after, '0', self::SCALE);
        }

        return $balances;
    }

    /**
     * Jumlah yang masih ditahan per pasangan (gudang, produk), dibaca dalam satu query.
     *
     * @param  Collection<int, array{warehouse_id: int, product_id: int}>  $pairs
     * @return array<string, string>
     */
    private function activeHolds(Collection $pairs): array
    {
        $now = Carbon::now();

        $rows = StockReservation::query()
            ->whereIn('product_id', $pairs->pluck('product_id')->unique()->values()->all())
            ->whereIn('warehouse_id', $pairs->pluck('warehouse_id')->unique()->values()->all())
            ->active()
            ->where(function (Builder $query) use ($now): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', $now);
            })
            ->get(['warehouse_id', 'product_id', 'reserved_qty', 'fulfilled_qty', 'released_qty']);

        $holds = [];

        foreach ($rows as $row) {
            $remaining = bcsub(bcsub((string) $row->reserved_qty, (string) $row->fulfilled_qty, self::SCALE), (string) $row->released_qty, self::SCALE);

            if (bccomp($remaining, '0', self::SCALE) <= 0) {
                continue;
            }

            $key = $this->key((int) $row->warehouse_id, (int) $row->product_id);
            $holds[$key] = bcadd($holds[$key] ?? '0', $remaining, self::SCALE);
        }

        return $holds;
    }

    /**
     * @param  array<string, string>  $balances
     * @param  array<string, string>  $holds
     * @return array<string, mixed>
     */
    private function evaluate(WarehouseReorderPoint $point, array $balances, array $holds): array
    {
        $key = $this->key((int) $point->warehouse_id, (int) $point->product_id);

        $onHand = $balances[$key] ?? '0.0000';
        $reserved = $holds[$key] ?? '0.0000';
        $atp = bcsub($onHand, $reserved, self::SCALE);

        $minQty = bcadd((string) $point->min_qty, '0', self::SCALE);
        $reorderQty = bcadd((string) $point->reorder_qty, '0', self::SCALE);
        $lowStock = bccomp($atp, $minQty, self::SCALE) <= 0;

        $shortfall = bccomp($minQty, $atp, self::SCALE) > 0
            ? bcsub($minQty, $atp, self::SCALE)
            : '0.0000';

        $effectiveAtp = bccomp($atp, '0', self::SCALE) > 0 ? $atp : '0.0000';

        $suggested = $reorderQty;

        if ($point->max_qty !== null) {
            $maxQty = bcadd((string) $point->max_qty, '0', self::SCALE);
            $headroom = bcsub($maxQty, $effectiveAtp, self::SCALE);

            if (bccomp($headroom, $reorderQty, self::SCALE) > 0) {
                $suggested = $headroom;
            }
        }

        return [
            'reorder_point_id' => (int) $point->id,
            'reorder_point' => $point,
            'low_stock' => $lowStock,
            'on_hand_qty' => $onHand,
            'reserved_qty' => $reserved,
            'available_to_promise' => $atp,
            'shortfall_qty' => $shortfall,
            'suggested_reorder_qty' => $suggested,
        ];
    }

    private function key(int $warehouseId, int $productId): string
    {
        return $warehouseId . ':' . $productId;
    }
}

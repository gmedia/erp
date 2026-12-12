<?php

namespace App\Actions\Reports;

use App\Models\Product;
use App\Models\WarehouseBin;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Laporan okupansi & utilisasi bin (T5C1-PR7, #1320).
 *
 * Saldo per bin dihitung dari `stock_movements` (quantity_in - quantity_out) per produk,
 * lalu dikalikan dimensi produk (`weight_kg`, `volume_m3`) untuk utilisasi berat/volume.
 * Seluruh aritmetika memakai BCMath; tidak ada cast float.
 *
 * Baris kosong tetap ditampilkan agar bin aktif yang belum terpakai terlihat. Ringkasan
 * dihitung dari baris setelah filter (bukan seluruh gudang) supaya konsisten dengan tabel.
 */
class IndexWmsBinOccupancyReportAction
{
    private const UNIT_SCALE = 4;

    private const WEIGHT_SCALE = 4;

    private const VOLUME_SCALE = 6;

    private const PERCENT_SCALE = 2;

    /**
     * @param  array<string, mixed>  $filters
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>, summary: array<string, mixed>}
     */
    public function execute(array $filters, int $companyId, ?int $allowedBranchId): array
    {
        $bins = $this->bins($filters, $companyId, $allowedBranchId);

        if ($bins->isEmpty()) {
            return $this->response([], $filters);
        }

        $stock = $this->stockByBin($bins->pluck('id')->map(fn ($id): int => (int) $id)->all());
        $products = $this->products($stock->pluck('product_id')->map(fn ($id): int => (int) $id)->unique()->all());
        $perBin = $this->aggregateStock($stock, $products);

        $rows = [];

        foreach ($bins as $bin) {
            $row = $this->row($bin, $perBin[(int) $bin->id] ?? null);

            if (($filters['only_empty'] ?? false) && ! $row['is_empty']) {
                continue;
            }

            if (($filters['only_over_capacity'] ?? false) && ! $row['is_over_capacity']) {
                continue;
            }

            $rows[] = $row;
        }

        return $this->response($rows, $filters);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return \Illuminate\Database\Eloquent\Collection<int, WarehouseBin>
     */
    private function bins(array $filters, int $companyId, ?int $allowedBranchId)
    {
        return WarehouseBin::query()
            ->where('company_id', $companyId)
            ->with([
                'warehouse:id,ulid,code,name,branch_id',
                'zone:id,ulid,code,name,zone_type',
                'rack:id,ulid,code,name',
            ])
            ->when(
                $allowedBranchId !== null,
                fn ($query) => $query->whereHas(
                    'warehouse',
                    fn ($warehouse) => $warehouse->where('branch_id', $allowedBranchId),
                ),
            )
            ->when(
                $filters['warehouse_id'] ?? null,
                fn ($query, mixed $id) => $query->where('warehouse_id', (int) $id),
            )
            ->when(
                $filters['warehouse_zone_id'] ?? null,
                fn ($query, mixed $id) => $query->where('warehouse_zone_id', (int) $id),
            )
            ->when(
                $filters['bin_type'] ?? null,
                fn ($query, mixed $type) => $query->where('bin_type', (string) $type),
            )
            ->when($filters['search'] ?? null, function ($query, mixed $search): void {
                $term = '%' . addcslashes((string) $search, '%_\\') . '%';

                $query->where(function ($inner) use ($term): void {
                    $inner->where('code', 'like', $term)
                        ->orWhere('barcode', 'like', $term)
                        ->orWhereHas('zone', fn ($zone) => $zone->where('code', 'like', $term)->orWhere('name', 'like', $term))
                        ->orWhereHas('warehouse', fn ($warehouse) => $warehouse->where('code', 'like', $term)->orWhere('name', 'like', $term));
                });
            })
            ->orderBy('warehouse_id')
            ->orderBy('warehouse_zone_id')
            ->orderBy('pick_sequence')
            ->orderBy('code')
            ->get();
    }

    /**
     * @param  list<int>  $binIds
     * @return Collection<int, stdClass>
     */
    private function stockByBin(array $binIds)
    {
        $rows = collect();

        // Chunk agar `whereIn` tetap ramping pada gudang besar (ribuan bin).
        foreach (array_chunk($binIds, 500) as $chunk) {
            $rows = $rows->merge(
                DB::table('stock_movements')
                    ->selectRaw('warehouse_bin_id as bin_id, product_id, SUM(quantity_in - quantity_out) as on_hand')
                    ->whereNotNull('warehouse_bin_id')
                    ->whereIn('warehouse_bin_id', $chunk)
                    ->groupBy('warehouse_bin_id', 'product_id')
                    ->get(),
            );
        }

        return $rows;
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, Product>
     */
    private function products(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return Product::query()
            ->whereIn('id', $productIds)
            ->get(['id', 'weight_kg', 'volume_m3'])
            ->keyBy('id')
            ->all();
    }

    /**
     * @param  Collection<int, stdClass>  $stock
     * @param  array<int, Product>  $products
     * @return array<int, array{units: string, weight: string, volume: string, has_weight: bool, has_volume: bool}>
     */
    private function aggregateStock($stock, array $products): array
    {
        $perBin = [];

        foreach ($stock as $row) {
            $onHand = $this->amount($row->on_hand, self::UNIT_SCALE);

            if (bccomp($onHand, '0', self::UNIT_SCALE) <= 0) {
                continue;
            }

            $binId = (int) $row->bin_id;
            $perBin[$binId] ??= [
                'units' => '0.0000',
                'weight' => '0.0000',
                'volume' => '0.000000',
                'has_weight' => false,
                'has_volume' => false,
            ];

            $perBin[$binId]['units'] = bcadd($perBin[$binId]['units'], $onHand, self::UNIT_SCALE);

            $product = $products[(int) $row->product_id] ?? null;

            if ($product?->weight_kg !== null) {
                $weight = bcmul($onHand, $this->amount($product->weight_kg, self::WEIGHT_SCALE), self::WEIGHT_SCALE);
                $perBin[$binId]['weight'] = bcadd($perBin[$binId]['weight'], $weight, self::WEIGHT_SCALE);
                $perBin[$binId]['has_weight'] = true;
            }

            if ($product?->volume_m3 !== null) {
                $volume = bcmul($onHand, $this->amount($product->volume_m3, self::VOLUME_SCALE), self::VOLUME_SCALE);
                $perBin[$binId]['volume'] = bcadd($perBin[$binId]['volume'], $volume, self::VOLUME_SCALE);
                $perBin[$binId]['has_volume'] = true;
            }
        }

        return $perBin;
    }

    /**
     * @param  array{units: string, weight: string, volume: string, has_weight: bool, has_volume: bool}|null  $aggregate
     * @return array<string, mixed>
     */
    private function row(WarehouseBin $bin, ?array $aggregate): array
    {
        $units = $aggregate['units'] ?? '0.0000';

        // Dimensi yang tidak dimiliki produk (berat/volume null) TIDAK boleh tampil sebagai 0 /
        // 0.00%: null menandakan "tidak diukur", berbeda dari "kosong".
        $weight = ($aggregate['has_weight'] ?? false) ? $aggregate['weight'] : null;
        $volume = ($aggregate['has_volume'] ?? false) ? $aggregate['volume'] : null;

        $unitPercent = $this->percent($units, $bin->max_units, self::UNIT_SCALE);
        $weightPercent = $weight === null ? null : $this->percent($weight, $bin->max_weight_kg, self::WEIGHT_SCALE);
        $volumePercent = $volume === null ? null : $this->percent($volume, $bin->max_volume_m3, self::VOLUME_SCALE);

        $overCapacity = $this->exceeds($units, $bin->max_units, self::UNIT_SCALE)
            || ($weight !== null && $this->exceeds($weight, $bin->max_weight_kg, self::WEIGHT_SCALE))
            || ($volume !== null && $this->exceeds($volume, $bin->max_volume_m3, self::VOLUME_SCALE));

        return [
            'bin_id' => (int) $bin->id,
            'bin_ulid' => $bin->ulid,
            'bin_code' => $bin->code,
            'bin_type' => $bin->bin_type,
            'is_active' => (bool) $bin->is_active,
            'is_pickable' => (bool) $bin->is_pickable,
            'pick_sequence' => (int) $bin->pick_sequence,
            'warehouse' => [
                'id' => (int) $bin->warehouse->id,
                'ulid' => $bin->warehouse->ulid,
                'code' => $bin->warehouse->code,
                'name' => $bin->warehouse->name,
            ],
            'zone' => [
                'id' => (int) $bin->zone->id,
                'ulid' => $bin->zone->ulid,
                'code' => $bin->zone->code,
                'name' => $bin->zone->name,
                'zone_type' => $bin->zone->zone_type,
            ],
            'rack' => $bin->rack === null ? null : [
                'id' => (int) $bin->rack->id,
                'ulid' => $bin->rack->ulid,
                'code' => $bin->rack->code,
                'name' => $bin->rack->name,
            ],
            'on_hand_units' => $units,
            'weight_used_kg' => $weight,
            'volume_used_m3' => $volume,
            'max_units' => $bin->max_units,
            'max_weight_kg' => $bin->max_weight_kg,
            'max_volume_m3' => $bin->max_volume_m3,
            'unit_utilization_percent' => $unitPercent,
            'weight_utilization_percent' => $weightPercent,
            'volume_utilization_percent' => $volumePercent,
            'is_over_capacity' => $overCapacity,
            'is_empty' => bccomp($units, '0', self::UNIT_SCALE) <= 0,
            'is_quarantine' => $bin->bin_type === 'quarantine' || $bin->zone->zone_type === 'quarantine',
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $filters
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>, summary: array<string, mixed>}
     */
    private function response(array $rows, array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(200, max(1, (int) ($filters['per_page'] ?? 25)));
        $total = count($rows);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;
        $slice = array_slice($rows, $offset, $perPage);

        $summary = [
            'bins' => $total,
            'empty_active_bins' => 0,
            'quarantine_bins' => 0,
            'over_capacity_bins' => 0,
            'on_hand_units' => '0.0000',
            'weight_used_kg' => '0.0000',
            'volume_used_m3' => '0.000000',
        ];

        foreach ($rows as $row) {
            if ($row['is_empty'] && $row['is_active']) {
                $summary['empty_active_bins']++;
            }

            if ($row['is_quarantine']) {
                $summary['quarantine_bins']++;
            }

            if ($row['is_over_capacity']) {
                $summary['over_capacity_bins']++;
            }

            $summary['on_hand_units'] = bcadd($summary['on_hand_units'], $row['on_hand_units'], self::UNIT_SCALE);

            if ($row['weight_used_kg'] !== null) {
                $summary['weight_used_kg'] = bcadd($summary['weight_used_kg'], $row['weight_used_kg'], self::WEIGHT_SCALE);
            }

            if ($row['volume_used_m3'] !== null) {
                $summary['volume_used_m3'] = bcadd($summary['volume_used_m3'], $row['volume_used_m3'], self::VOLUME_SCALE);
            }
        }

        return [
            'data' => $slice,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
                'from' => $total === 0 ? 0 : $offset + 1,
                'to' => $total === 0 ? 0 : min($offset + $perPage, $total),
            ],
            'summary' => $summary,
        ];
    }

    private function percent(string $used, mixed $capacity, int $scale): ?string
    {
        if ($capacity === null) {
            return null;
        }

        $limit = $this->amount($capacity, $scale);

        if (bccomp($limit, '0', $scale) <= 0) {
            return null;
        }

        return bcdiv(bcmul($used, '100', $scale), $limit, self::PERCENT_SCALE);
    }

    private function exceeds(string $used, mixed $capacity, int $scale): bool
    {
        if ($capacity === null) {
            return false;
        }

        $limit = $this->amount($capacity, $scale);

        return bccomp($limit, '0', $scale) > 0 && bccomp($used, $limit, $scale) > 0;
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

        if (str_contains($text, 'e') || str_contains($text, 'E')) {
            return bcadd('0', '0', $scale);
        }

        return bcadd($text, '0', $scale);
    }
}

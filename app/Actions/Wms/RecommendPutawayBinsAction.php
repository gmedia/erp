<?php

namespace App\Actions\Wms;

use App\Exceptions\ApiErrorException;
use App\Models\Product;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Models\WarehousePutawayRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Mesin rekomendasi directed putaway (T5C1-PR2, #1310).
 *
 * Deterministik dan murni BCMath (tanpa cast float):
 * 1. Aturan aktif yang cocok (produk/kategori) diurutkan `priority` lalu `id`.
 * 2. Okupansi bin dihitung real-time dari `stock_movements.warehouse_bin_id`
 *    (SUM(quantity_in) - SUM(quantity_out)).
 * 3. Bin kandidat wajib aktif, `is_putaway_allowed`, cocok tipe bin/zona/kelas suhu aturan,
 *    dan masih memenuhi `max_units`, `max_weight_kg`, `max_volume_m3`.
 * 4. Di dalam satu aturan, bin diurutkan skor afinitas (lot lebih kuat dari produk) lalu
 *    `pick_sequence`, `code`, `id`.
 *
 * Berat/volume per unit tidak tersedia di master produk, sehingga dikirim pemanggil
 * (`unit_weight_kg`, `unit_volume_m3`). Bila salah satu tidak dikirim, batas berat/volume
 * terkait tidak dapat diverifikasi dan dilewati; okupansi berat/volume memakai estimasi
 * jumlah unit bin dikali metrik per unit produk yang sedang ditempatkan.
 */
class RecommendPutawayBinsAction
{
    public const UNIT_SCALE = 4;

    public const WEIGHT_SCALE = 4;

    public const VOLUME_SCALE = 6;

    /**
     * @return list<array{
     *     bin: WarehouseBin,
     *     rule: WarehousePutawayRule,
     *     occupancy: array{units: string, weight_kg: string|null, volume_m3: string|null},
     *     available: array{units: string|null, weight_kg: string|null, volume_m3: string|null},
     *     affinity: array{same_product: bool, same_lot: bool, score: int}
     * }>
     */
    public function execute(
        int $companyId,
        Warehouse $warehouse,
        Product $product,
        string $quantity,
        ?int $productLotId = null,
        ?string $unitWeightKg = null,
        ?string $unitVolumeM3 = null,
        int $limit = 10,
    ): array {
        $quantity = $this->decimal($quantity, self::UNIT_SCALE);
        $unitWeightKg = $this->nullableDecimal($unitWeightKg, self::WEIGHT_SCALE);
        $unitVolumeM3 = $this->nullableDecimal($unitVolumeM3, self::VOLUME_SCALE);

        $rules = $this->matchingRules($companyId, $warehouse, $product);

        if ($rules === []) {
            throw ApiErrorException::translated(422, 'wms.putaway_rule_not_found', 'wms.putaway_rule_not_found');
        }

        $bins = WarehouseBin::query()
            ->with('zone')
            ->where('company_id', $companyId)
            ->where('warehouse_id', $warehouse->id)
            ->where('is_active', true)
            ->where('is_putaway_allowed', true)
            ->whereHas('zone', fn (Builder $zone) => $zone->where('is_active', true))
            ->where(fn (Builder $rack) => $rack
                ->whereNull('warehouse_rack_id')
                ->orWhereHas('rack', fn (Builder $inner) => $inner->where('is_active', true)))
            ->orderBy('pick_sequence')
            ->orderBy('code')
            ->orderBy('id')
            ->get();

        $binIds = $bins->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

        $occupiedUnits = $this->occupiedUnitsByBin($warehouse->id, $binIds);
        $sameProductUnits = $this->productUnitsByBin($warehouse->id, $product->id, $binIds);
        $sameLotUnits = $productLotId === null
            ? []
            : $this->lotUnitsByBin($warehouse->id, $productLotId, $binIds);

        $recommendations = [];
        $seen = [];

        foreach ($rules as $rule) {
            $candidates = [];

            foreach ($bins as $bin) {
                if (isset($seen[$bin->id]) || ! $this->matchesRuleTarget($bin, $rule)) {
                    continue;
                }

                $occupied = $this->clampZero($occupiedUnits[$bin->id] ?? '0', self::UNIT_SCALE);

                if (! $this->withinCapacity($occupied, $quantity, $bin->max_units, self::UNIT_SCALE)) {
                    continue;
                }

                $occupiedWeight = $unitWeightKg === null ? null : bcmul($occupied, $unitWeightKg, self::WEIGHT_SCALE);
                $incomingWeight = $unitWeightKg === null ? null : bcmul($quantity, $unitWeightKg, self::WEIGHT_SCALE);

                if (
                    $occupiedWeight !== null
                    && $incomingWeight !== null
                    && ! $this->withinCapacity($occupiedWeight, $incomingWeight, $bin->max_weight_kg, self::WEIGHT_SCALE)
                ) {
                    continue;
                }

                $occupiedVolume = $unitVolumeM3 === null ? null : bcmul($occupied, $unitVolumeM3, self::VOLUME_SCALE);
                $incomingVolume = $unitVolumeM3 === null ? null : bcmul($quantity, $unitVolumeM3, self::VOLUME_SCALE);

                if (
                    $occupiedVolume !== null
                    && $incomingVolume !== null
                    && ! $this->withinCapacity($occupiedVolume, $incomingVolume, $bin->max_volume_m3, self::VOLUME_SCALE)
                ) {
                    continue;
                }

                $hasSameProduct = bccomp($sameProductUnits[$bin->id] ?? '0', '0', self::UNIT_SCALE) > 0;
                $hasSameLot = bccomp($sameLotUnits[$bin->id] ?? '0', '0', self::UNIT_SCALE) > 0;

                $candidates[] = [
                    'bin' => $bin,
                    'rule' => $rule,
                    'occupancy' => [
                        'units' => $occupied,
                        'weight_kg' => $occupiedWeight,
                        'volume_m3' => $occupiedVolume,
                    ],
                    'available' => [
                        'units' => $this->remaining($bin->max_units, $occupied, self::UNIT_SCALE),
                        'weight_kg' => $this->remaining($bin->max_weight_kg, $occupiedWeight, self::WEIGHT_SCALE),
                        'volume_m3' => $this->remaining($bin->max_volume_m3, $occupiedVolume, self::VOLUME_SCALE),
                    ],
                    'affinity' => [
                        'same_product' => $hasSameProduct,
                        'same_lot' => $hasSameLot,
                        'score' => $this->affinityScore($rule, $hasSameProduct, $hasSameLot),
                    ],
                ];
            }

            usort($candidates, static function (array $left, array $right): int {
                return $right['affinity']['score'] <=> $left['affinity']['score']
                    ?: $left['bin']->pick_sequence <=> $right['bin']->pick_sequence
                    ?: strcmp((string) $left['bin']->code, (string) $right['bin']->code)
                    ?: $left['bin']->id <=> $right['bin']->id;
            });

            foreach ($candidates as $candidate) {
                $seen[$candidate['bin']->id] = true;
                $recommendations[] = $candidate;

                if (count($recommendations) >= $limit) {
                    return $recommendations;
                }
            }
        }

        if ($recommendations === []) {
            throw ApiErrorException::translated(422, 'wms.putaway_no_capacity', 'wms.putaway_no_capacity');
        }

        return $recommendations;
    }

    /**
     * @return list<WarehousePutawayRule>
     */
    private function matchingRules(int $companyId, Warehouse $warehouse, Product $product): array
    {
        return WarehousePutawayRule::query()
            ->where('company_id', $companyId)
            ->where('warehouse_id', $warehouse->id)
            ->where('is_active', true)
            ->where(function (Builder $query) use ($product): void {
                $query->whereNull('product_id')->orWhere('product_id', $product->id);
            })
            ->where(function (Builder $query) use ($product): void {
                $query->whereNull('product_category_id')->orWhere('product_category_id', $product->product_category_id);
            })
            ->orderBy('priority')
            ->orderBy('id')
            ->get()
            ->all();
    }

    private function matchesRuleTarget(WarehouseBin $bin, WarehousePutawayRule $rule): bool
    {
        if ($bin->bin_type !== $rule->target_bin_type) {
            return false;
        }

        if ($rule->target_zone_id !== null && (int) $bin->warehouse_zone_id !== $rule->target_zone_id) {
            return false;
        }

        return $rule->required_temperature_class === null
            || $bin->zone->temperature_class === $rule->required_temperature_class;
    }

    /**
     * @param  list<int>  $binIds
     * @return array<int, string>
     */
    private function occupiedUnitsByBin(int $warehouseId, array $binIds): array
    {
        $rows = DB::table('stock_movements')
            ->where('warehouse_id', $warehouseId)
            ->whereIn('warehouse_bin_id', $binIds)
            ->selectRaw('warehouse_bin_id, SUM(quantity_in) AS total_in, SUM(quantity_out) AS total_out')
            ->groupBy('warehouse_bin_id')
            ->get();

        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row->warehouse_bin_id] = bcsub(
                $this->decimal($row->total_in, self::UNIT_SCALE),
                $this->decimal($row->total_out, self::UNIT_SCALE),
                self::UNIT_SCALE,
            );
        }

        return $map;
    }

    /**
     * @param  list<int>  $binIds
     * @return array<int, string>
     */
    private function productUnitsByBin(int $warehouseId, int $productId, array $binIds): array
    {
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
                $this->decimal($row->total_in, self::UNIT_SCALE),
                $this->decimal($row->total_out, self::UNIT_SCALE),
                self::UNIT_SCALE,
            );
        }

        return $map;
    }

    /**
     * @param  list<int>  $binIds
     * @return array<int, string>
     */
    private function lotUnitsByBin(int $warehouseId, int $productLotId, array $binIds): array
    {
        $rows = DB::table('stock_movement_lots')
            ->join('stock_movements', 'stock_movements.id', '=', 'stock_movement_lots.stock_movement_id')
            ->where('stock_movements.warehouse_id', $warehouseId)
            ->whereIn('stock_movements.warehouse_bin_id', $binIds)
            ->where('stock_movement_lots.product_lot_id', $productLotId)
            ->selectRaw(
                'stock_movements.warehouse_bin_id AS bin_id, '
                . 'SUM(CASE WHEN stock_movements.quantity_in > 0 THEN stock_movement_lots.quantity ELSE -stock_movement_lots.quantity END) AS net_qty',
            )
            ->groupBy('stock_movements.warehouse_bin_id')
            ->get();

        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row->bin_id] = $this->decimal($row->net_qty, self::UNIT_SCALE);
        }

        return $map;
    }

    private function affinityScore(WarehousePutawayRule $rule, bool $hasSameProduct, bool $hasSameLot): int
    {
        $score = 0;

        if ($rule->prefer_same_product_bin && $hasSameProduct) {
            $score += 1;
        }

        if ($rule->prefer_same_lot_bin && $hasSameLot) {
            $score += 2;
        }

        return $score;
    }

    private function withinCapacity(string $occupied, string $incoming, mixed $maximum, int $scale): bool
    {
        if ($maximum === null || $maximum === '') {
            return true;
        }

        return bccomp(
            bcadd($occupied, $incoming, $scale),
            $this->decimal($maximum, $scale),
            $scale,
        ) <= 0;
    }

    private function remaining(mixed $maximum, ?string $occupied, int $scale): ?string
    {
        if ($maximum === null || $maximum === '' || $occupied === null) {
            return null;
        }

        return bcsub($this->decimal($maximum, $scale), $occupied, $scale);
    }

    private function clampZero(string $value, int $scale): string
    {
        $value = $this->decimal($value, $scale);

        return bccomp($value, '0', $scale) < 0 ? bcadd('0', '0', $scale) : $value;
    }

    private function decimal(mixed $value, int $scale): string
    {
        if ($value === null || $value === '') {
            return bcadd('0', '0', $scale);
        }

        return bcadd((string) $value, '0', $scale);
    }

    private function nullableDecimal(mixed $value, int $scale): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->decimal($value, $scale);
    }
}

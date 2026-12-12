<?php

namespace App\Http\Resources\Wms;

use App\Actions\Wms\RecommendPutawayBinsAction;
use App\Models\Product;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Models\WarehousePutawayRule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Resource hasil rekomendasi bin putaway (T5C1-PR2, #1310).
 *
 * @property array{
 *     warehouse: Warehouse,
 *     product: Product,
 *     quantity: string,
 *     recommendations: list<array{
 *         bin: WarehouseBin,
 *         rule: WarehousePutawayRule,
 *         occupancy: array{units: string, weight_kg: string|null, volume_m3: string|null},
 *         available: array{units: string|null, weight_kg: string|null, volume_m3: string|null},
 *         affinity: array{same_product: bool, same_lot: bool, score: int}
 *     }>
 * } $resource
 */
class PutawayRecommendationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $warehouse = $this->resource['warehouse'];
        $product = $this->resource['product'];

        return [
            'warehouse' => [
                'id' => $warehouse->id,
                'ulid' => $warehouse->ulid,
                'code' => $warehouse->code,
                'name' => $warehouse->name,
            ],
            'product' => [
                'id' => $product->id,
                'ulid' => $product->ulid,
                'code' => $product->code,
                'name' => $product->name,
                'product_category_id' => $product->product_category_id,
            ],
            'quantity' => bcadd((string) $this->resource['quantity'], '0', RecommendPutawayBinsAction::UNIT_SCALE),
            'recommendations' => array_map(
                fn (array $row): array => $this->recommendationRow($row),
                $this->resource['recommendations'],
            ),
        ];
    }

    /**
     * @param  array{
     *     bin: WarehouseBin,
     *     rule: WarehousePutawayRule,
     *     occupancy: array{units: string, weight_kg: string|null, volume_m3: string|null},
     *     available: array{units: string|null, weight_kg: string|null, volume_m3: string|null},
     *     affinity: array{same_product: bool, same_lot: bool, score: int}
     * }  $row
     * @return array<string, mixed>
     */
    private function recommendationRow(array $row): array
    {
        $bin = $row['bin'];
        $rule = $row['rule'];

        return [
            'bin' => [
                'id' => $bin->id,
                'ulid' => $bin->ulid,
                'code' => $bin->code,
                'barcode' => $bin->barcode,
                'bin_type' => $bin->bin_type,
                'pick_sequence' => $bin->pick_sequence,
                'max_units' => $bin->max_units,
                'max_weight_kg' => $bin->max_weight_kg,
                'max_volume_m3' => $bin->max_volume_m3,
                'zone' => [
                    'id' => $bin->zone->id,
                    'ulid' => $bin->zone->ulid,
                    'code' => $bin->zone->code,
                    'name' => $bin->zone->name,
                    'temperature_class' => $bin->zone->temperature_class,
                ],
            ],
            'rule' => [
                'id' => $rule->id,
                'ulid' => $rule->ulid,
                'name' => $rule->name,
                'priority' => $rule->priority,
            ],
            'occupancy' => $row['occupancy'],
            'available' => $row['available'],
            'affinity' => $row['affinity'],
        ];
    }
}

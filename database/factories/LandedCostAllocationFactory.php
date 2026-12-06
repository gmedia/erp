<?php

namespace Database\Factories;

use App\Models\GoodsReceiptItem;
use App\Models\LandedCost;
use App\Models\LandedCostAllocation;
use App\Models\Product;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LandedCostAllocation>
 */
class LandedCostAllocationFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = LandedCostAllocation::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'landed_cost_id' => LandedCost::factory(),
            'goods_receipt_item_id' => GoodsReceiptItem::factory(),
            'product_id' => Product::factory(),
            'warehouse_id' => Warehouse::factory(),
            'original_qty' => '10.00',
            'remaining_qty_at_post' => '10.00',
            'allocated_amount' => '0.00',
            'inventory_amount' => '0.00',
            'cogs_amount' => '0.00',
            'unit_cost_delta' => '0.000000',
        ];
    }
}

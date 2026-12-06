<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SalesOrderItem>
 */
class SalesOrderItemFactory extends Factory
{
    protected $model = SalesOrderItem::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $quantity = fake()->randomElement(['1.00', '2.00', '5.00', '10.00']);
        $unitPrice = fake()->randomElement(['150000.00', '275000.00', '1250000.00']);

        return [
            'sales_order_id' => SalesOrder::factory(),
            'sales_quotation_item_id' => null,
            'product_id' => Product::factory(),
            'warehouse_id' => Warehouse::factory(),
            'item_type' => SalesOrderItem::ITEM_TYPE_STOCKABLE,
            'unit_id' => null,
            'account_id' => null,
            'description' => fake()->words(3, true),
            'quantity' => $quantity,
            'delivered_quantity' => 0,
            'returned_quantity' => 0,
            'billed_quantity' => 0,
            'unit_price' => $unitPrice,
            'price_source' => SalesOrderItem::PRICE_SOURCE_CATALOG_DEFAULT,
            'discount_percent' => 0,
            'tax_group_id' => null,
            'tax_rule_id' => null,
            'tax_percent' => 0,
            'is_tax_inclusive' => false,
            'tax_amount' => 0,
            'line_total' => bcmul($quantity, $unitPrice, 2),
            'sort_order' => 0,
        ];
    }

    /**
     * Baris jasa: tanpa gudang, tanpa reservasi.
     */
    public function service(): static
    {
        return $this->state(fn (): array => [
            'item_type' => SalesOrderItem::ITEM_TYPE_SERVICE,
            'warehouse_id' => null,
        ]);
    }
}

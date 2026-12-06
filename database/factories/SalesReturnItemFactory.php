<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SalesReturnItem>
 */
class SalesReturnItemFactory extends Factory
{
    protected $model = SalesReturnItem::class;

    public function definition(): array
    {
        return [
            'sales_return_id' => SalesReturn::factory(),
            'delivery_order_item_id' => null,
            'sales_order_item_id' => null,
            'customer_invoice_item_id' => null,
            'product_id' => Product::factory(),
            'unit_id' => null,
            'quantity' => 1,
            'unit_price' => 0,
            'unit_cost' => 0,
            'cogs_amount' => 0,
            'subtotal' => 0,
            'tax_amount' => 0,
            'line_total' => 0,
            'tax_group_id' => null,
            'notes' => null,
        ];
    }
}

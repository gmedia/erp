<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\StockReservation;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<StockReservation>
 */
class StockReservationFactory extends Factory
{
    protected $model = StockReservation::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ulid' => (string) Str::ulid(),
            'company_id' => 1,
            'branch_id' => Branch::factory(),
            'warehouse_id' => Warehouse::factory(),
            'product_id' => Product::factory(),
            'sales_order_id' => SalesOrder::factory(),
            'sales_order_item_id' => SalesOrderItem::factory(),
            'reserved_qty' => '5.00',
            'fulfilled_qty' => '0.00',
            'released_qty' => '0.00',
            'status' => StockReservation::STATUS_ACTIVE,
            'expires_at' => null,
            'created_by' => null,
        ];
    }
}

<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\SalesOrder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @extends Factory<SalesOrder>
 */
class SalesOrderFactory extends Factory
{
    protected $model = SalesOrder::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $date = Carbon::today();

        return [
            'ulid' => (string) Str::ulid(),
            'order_number' => 'SO-' . $date->format('Y') . '-' . fake()->unique()->numerify('######'),
            'sales_quotation_id' => null,
            'customer_id' => Customer::factory(),
            'branch_id' => Branch::factory(),
            'company_id' => 1,
            'default_warehouse_id' => null,
            'department_id' => null,
            'order_date' => $date->toDateString(),
            'expected_delivery_date' => $date->copy()->addDays(7)->toDateString(),
            'billing_mode' => SalesOrder::BILLING_MODE_STANDARD,
            'currency' => 'IDR',
            'subtotal' => 0,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'grand_total' => 0,
            'billed_amount' => 0,
            'status' => SalesOrder::STATUS_DRAFT,
            'credit_override_approved' => false,
            'payment_terms' => null,
            'notes' => null,
            'created_by' => null,
            'confirmed_by' => null,
            'confirmed_at' => null,
        ];
    }
}

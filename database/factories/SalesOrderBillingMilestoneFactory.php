<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\SalesOrder;
use App\Models\SalesOrderBillingMilestone;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SalesOrderBillingMilestone>
 */
class SalesOrderBillingMilestoneFactory extends Factory
{
    protected $model = SalesOrderBillingMilestone::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ulid' => (string) Str::ulid(),
            'sales_order_id' => SalesOrder::factory(),
            'branch_id' => Branch::factory(),
            'company_id' => 1,
            'sequence' => 1,
            'name' => 'Uang Muka 30%',
            'percentage' => '30.00',
            'amount' => '0.00',
            'due_condition' => 'Dibayar saat konfirmasi pesanan',
            'customer_invoice_id' => null,
            'status' => SalesOrderBillingMilestone::STATUS_PENDING,
        ];
    }
}

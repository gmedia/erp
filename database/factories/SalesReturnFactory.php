<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\SalesReturn;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @extends Factory<SalesReturn>
 */
class SalesReturnFactory extends Factory
{
    protected $model = SalesReturn::class;

    public function definition(): array
    {
        $date = Carbon::today();

        return [
            'ulid' => (string) Str::ulid(),
            'company_id' => 1,
            'branch_id' => Branch::factory(),
            'fiscal_year_id' => FiscalYear::factory(),
            'return_number' => 'SR-' . $date->format('Y') . '-' . fake()->unique()->numerify('######'),
            'sales_order_id' => null,
            'delivery_order_id' => null,
            'customer_invoice_id' => null,
            'customer_id' => Customer::factory(),
            'warehouse_id' => Warehouse::factory(),
            'return_date' => $date->toDateString(),
            'reason' => 'damaged',
            'status' => SalesReturn::STATUS_DRAFT,
            'subtotal' => 0,
            'tax_amount' => 0,
            'grand_total' => 0,
            'credit_note_id' => null,
            'tax_invoice_id' => null,
            'cogs_journal_entry_id' => null,
            'notes' => null,
            'created_by' => null,
            'confirmed_by' => null,
            'cancelled_by' => null,
            'confirmed_at' => null,
            'cancelled_at' => null,
        ];
    }

    public function confirmed(): static
    {
        return $this->state(fn (): array => [
            'status' => SalesReturn::STATUS_CONFIRMED,
            'confirmed_at' => now(),
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (): array => [
            'status' => SalesReturn::STATUS_CANCELLED,
            'cancelled_at' => now(),
        ]);
    }
}

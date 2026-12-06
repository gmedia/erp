<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\SalesQuotation;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @extends Factory<SalesQuotation>
 */
class SalesQuotationFactory extends Factory
{
    protected $model = SalesQuotation::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $date = Carbon::today();

        return [
            'ulid' => (string) Str::ulid(),
            'quotation_number' => 'SQ-' . $date->format('Y') . '-' . fake()->unique()->numerify('######'),
            'customer_id' => Customer::factory(),
            'branch_id' => Branch::factory(),
            'company_id' => 1,
            'department_id' => null,
            'quotation_date' => $date->toDateString(),
            'valid_until' => $date->copy()->addDays(30)->toDateString(),
            'currency' => 'IDR',
            'subtotal' => 0,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'grand_total' => 0,
            'status' => SalesQuotation::STATUS_DRAFT,
            'payment_terms' => null,
            'notes' => null,
            'created_by' => null,
        ];
    }
}

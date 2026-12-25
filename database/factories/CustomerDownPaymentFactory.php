<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerDownPayment;
use App\Models\FiscalYear;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Uang muka IDR tanpa PPN. `company_id` mengikuti cabang lewat AssignsCompanyId.
 *
 * @extends Factory<CustomerDownPayment>
 */
class CustomerDownPaymentFactory extends Factory
{
    protected $model = CustomerDownPayment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'branch_id' => Branch::factory(),
            'fiscal_year_id' => FiscalYear::factory(),
            'customer_id' => Customer::factory(),
            'dp_number' => 'DP-' . $this->faker->unique()->numerify('########'),
            'dp_date' => now()->toDateString(),
            'payment_method' => 'bank_transfer',
            'bank_account_id' => Account::factory(),
            'currency' => 'IDR',
            'exchange_rate' => '1.000000',
            'amount' => '1000000.00',
            'total_amount' => '1000000.00',
            'base_amount' => '1000000.00',
            'status' => CustomerDownPayment::STATUS_DRAFT,
        ];
    }

    /**
     * Hanya status: jurnalnya tidak dibuat. Test yang butuh jurnal memakai alur konfirmasi.
     */
    public function confirmed(): static
    {
        return $this->state(fn (): array => [
            'status' => CustomerDownPayment::STATUS_CONFIRMED,
            'confirmed_at' => now(),
        ]);
    }
}

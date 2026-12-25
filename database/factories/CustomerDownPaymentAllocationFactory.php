<?php

namespace Database\Factories;

use App\Models\CustomerDownPayment;
use App\Models\CustomerDownPaymentAllocation;
use App\Models\CustomerInvoice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Pemakaian aktif tanpa PPN dan tanpa jurnal; saldo uang muka dan faktur tidak ikut diubah. Test yang butuh keduanya
 * memakai CustomerDownPaymentAllocationWorkflowAction.
 *
 * @extends Factory<CustomerDownPaymentAllocation>
 */
class CustomerDownPaymentAllocationFactory extends Factory
{
    protected $model = CustomerDownPaymentAllocation::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'customer_down_payment_id' => CustomerDownPayment::factory()->confirmed(),
            'customer_invoice_id' => CustomerInvoice::factory()->sent(),
            'company_id' => fn (array $attributes): int => CustomerDownPayment::query()
                ->whereKey($attributes['customer_down_payment_id'])
                ->sole()
                ->company_id,
            'application_date' => now()->toDateString(),
            'amount' => '100000.00',
            'net_amount' => '100000.00',
            'tax_amount' => '0.00',
            'status' => CustomerDownPaymentAllocation::STATUS_ACTIVE,
        ];
    }

    public function reversed(): static
    {
        return $this->state(fn (): array => [
            'status' => CustomerDownPaymentAllocation::STATUS_REVERSED,
            'reversal_date' => now()->toDateString(),
            'reversal_reason' => 'Salah pilih faktur',
            'reversed_at' => now(),
        ]);
    }
}

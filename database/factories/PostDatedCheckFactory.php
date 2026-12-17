<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\PostDatedCheck;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<PostDatedCheck>
 */
class PostDatedCheckFactory extends Factory
{
    protected $model = PostDatedCheck::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $issueDate = now();
        $amount = '1000000.00';

        return [
            'ulid' => (string) Str::ulid(),
            'company_id' => Company::factory(),
            'branch_id' => Branch::factory(),
            'document_number' => 'GM-AR-' . $issueDate->format('Y') . '-' . strtoupper(Str::random(8)),
            'direction' => PostDatedCheck::DIRECTION_RECEIVABLE,
            'check_number' => 'CHK-' . $this->faker->numerify('########'),
            'issuer_bank_name' => $this->faker->company() . ' Bank',
            'bank_account_id' => null,
            'customer_id' => null,
            'supplier_id' => null,
            'issue_date' => $issueDate->toDateString(),
            'maturity_date' => $issueDate->copy()->addDays(30)->toDateString(),
            'deposited_at' => null,
            'cleared_date' => null,
            'bounced_date' => null,
            'bounce_reason' => null,
            'currency_code' => 'IDR',
            'exchange_rate' => '1.000000',
            'amount' => $amount,
            'base_amount' => $amount,
            'status' => PostDatedCheck::STATUS_RECEIVED,
            'notes' => null,
            'created_by' => null,
        ];
    }

    public function receivable(?Customer $customer = null): static
    {
        return $this->state(fn (): array => [
            'direction' => PostDatedCheck::DIRECTION_RECEIVABLE,
            'customer_id' => $customer?->id,
            'supplier_id' => null,
        ]);
    }

    public function payable(?Supplier $supplier = null): static
    {
        return $this->state(fn (): array => [
            'direction' => PostDatedCheck::DIRECTION_PAYABLE,
            'customer_id' => null,
            'supplier_id' => $supplier?->id,
        ]);
    }

    public function deposited(): static
    {
        return $this->state(fn (): array => [
            'status' => PostDatedCheck::STATUS_DEPOSITED,
            'deposited_at' => now()->toDateString(),
        ]);
    }

    public function cleared(): static
    {
        return $this->state(fn (): array => [
            'status' => PostDatedCheck::STATUS_CLEARED,
            'cleared_date' => now()->toDateString(),
        ]);
    }

    public function bounced(): static
    {
        return $this->state(fn (): array => [
            'status' => PostDatedCheck::STATUS_BOUNCED,
            'bounced_date' => now()->toDateString(),
            'bounce_reason' => 'Insufficient funds',
        ]);
    }
}

<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Kontrabon;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Kontrabon>
 */
class KontrabonFactory extends Factory
{
    protected $model = Kontrabon::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ulid' => (string) Str::ulid(),
            'kontrabon_number' => 'KTR-' . Str::ulid(),
            'company_id' => Company::factory(),
            'branch_id' => Branch::factory(),
            'type' => Kontrabon::TYPE_RECEIVABLE,
            'customer_id' => null,
            'supplier_id' => null,
            'status' => Kontrabon::STATUS_DRAFT,
            'receipt_date' => null,
            'agreed_due_date' => null,
            'recipient_name' => null,
            'reference_number' => null,
            'notes' => $this->faker->optional()->sentence(),
            'created_by' => null,
            'acknowledged_by' => null,
            'cancelled_by' => null,
            'submitted_at' => null,
            'acknowledged_at' => null,
            'completed_at' => null,
            'cancelled_at' => null,
        ];
    }

    public function receivable(?Customer $customer = null): static
    {
        return $this->state(fn (): array => [
            'type' => Kontrabon::TYPE_RECEIVABLE,
            'customer_id' => $customer?->id,
            'supplier_id' => null,
        ]);
    }

    public function payable(?Supplier $supplier = null): static
    {
        return $this->state(fn (): array => [
            'type' => Kontrabon::TYPE_PAYABLE,
            'customer_id' => null,
            'supplier_id' => $supplier?->id,
        ]);
    }

    public function acknowledged(): static
    {
        return $this->state(fn (): array => [
            'status' => Kontrabon::STATUS_ACKNOWLEDGED,
            'receipt_date' => now()->toDateString(),
            'agreed_due_date' => now()->addDays(30)->toDateString(),
            'recipient_name' => $this->faker->name(),
            'acknowledged_at' => now(),
        ]);
    }
}

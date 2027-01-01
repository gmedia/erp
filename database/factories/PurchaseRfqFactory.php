<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\PurchaseRfq;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PurchaseRfq>
 */
class PurchaseRfqFactory extends Factory
{
    protected $model = PurchaseRfq::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'purchase_request_id' => null,
            'number' => 'RFQ-' . date('Y') . '-' . str_pad((string) random_int(1, 9999), 4, '0', STR_PAD_LEFT),
            'title' => fake()->sentence(4),
            'currency_code' => 'IDR',
            'due_date' => now()->addDays(7)->toDateString(),
            'status' => PurchaseRfq::STATUS_DRAFT,
            'awarded_supplier_id' => null,
            'awarded_purchase_order_id' => null,
            'notes' => null,
            'created_by' => null,
            'updated_by' => null,
            'sent_at' => null,
            'awarded_at' => null,
            'cancelled_at' => null,
            'cancellation_reason' => null,
        ];
    }
}

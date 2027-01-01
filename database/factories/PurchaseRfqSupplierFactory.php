<?php

namespace Database\Factories;

use App\Models\PurchaseRfq;
use App\Models\PurchaseRfqSupplier;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PurchaseRfqSupplier>
 */
class PurchaseRfqSupplierFactory extends Factory
{
    protected $model = PurchaseRfqSupplier::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'purchase_rfq_id' => PurchaseRfq::factory(),
            'supplier_id' => Supplier::factory(),
            'invited_at' => null,
            'responded_at' => null,
            'status' => PurchaseRfqSupplier::STATUS_INVITED,
            'notes' => null,
        ];
    }
}

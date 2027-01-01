<?php

namespace Database\Factories;

use App\Models\PurchaseRfqItem;
use App\Models\PurchaseRfqQuote;
use App\Models\PurchaseRfqSupplier;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PurchaseRfqQuote>
 */
class PurchaseRfqQuoteFactory extends Factory
{
    protected $model = PurchaseRfqQuote::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'purchase_rfq_id' => PurchaseRfq::factory(),
            'purchase_rfq_supplier_id' => PurchaseRfqSupplier::factory(),
            'purchase_rfq_item_id' => PurchaseRfqItem::factory(),
            'unit_price' => '1000.0000',
            'lead_time_days' => 3,
            'validity_date' => null,
            'notes' => null,
            'is_selected' => false,
        ];
    }
}

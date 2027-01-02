<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\RecurringDocument;
use App\Models\RecurringDocumentLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RecurringDocumentLine>
 */
class RecurringDocumentLineFactory extends Factory
{
    protected $model = RecurringDocumentLine::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'recurring_document_id' => RecurringDocument::factory(),
            'line_order' => 1,
            'product_id' => null,
            'account_id' => Account::factory(),
            'unit_id' => null,
            'description' => fake()->sentence(3),
            'quantity' => '1.00',
            'unit_price' => fake()->randomFloat(2, 10000, 500000),
            'discount_percent' => '0.00',
            'tax_rule_id' => null,
            'tax_percent' => '0.00',
            'notes' => null,
        ];
    }
}

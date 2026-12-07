<?php

namespace Database\Factories;

use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use App\Models\ExpenseClaimLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ExpenseClaimLine>
 */
class ExpenseClaimLineFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'expense_claim_id' => ExpenseClaim::factory(),
            'expense_category_id' => ExpenseCategory::factory(),
            'department_id' => null,
            'expense_date' => now()->toDateString(),
            'description' => 'Biaya operasional kunjungan lapangan',
            'amount' => '250000.00',
            'base_amount' => '250000.00',
            'receipt_path' => null,
        ];
    }
}

<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\ExpenseCategory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ExpenseCategory>
 */
class ExpenseCategoryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => 'KAT-' . strtoupper(Str::random(6)),
            'name' => $this->faker->randomElement(['Bahan Bakar Operasional', 'Alat Tulis Kantor', 'Konsumsi Tamu', 'Biaya Kurir']),
            'default_account_id' => fn (): ?int => Account::query()
                ->whereHas('coaVersion', fn ($query) => $query->where('name', 'COA 2026 Enhanced'))
                ->where('code', '52000')
                ->value('id'),
            'requires_receipt' => true,
            'max_amount_per_claim' => '750000.00',
            'is_active' => true,
        ];
    }
}

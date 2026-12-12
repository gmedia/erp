<?php

namespace Database\Factories;

use App\Models\BankReconciliationRule;
use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BankReconciliationRule>
 */
class BankReconciliationRuleFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = BankReconciliationRule::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'bank_account_id' => null,
            'name' => 'Rule ' . $this->faker->unique()->bothify('####-??'),
            'priority' => BankReconciliationRule::DEFAULT_PRIORITY,
            'is_active' => true,
            'date_tolerance_days' => BankReconciliationRule::DEFAULT_DATE_TOLERANCE_DAYS,
            'amount_tolerance' => '0.00',
            'reference_pattern' => null,
            'description_keyword' => null,
            'auto_confirm_exact' => false,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }

    public function autoConfirmExact(): static
    {
        return $this->state([
            'amount_tolerance' => '0.00',
            'auto_confirm_exact' => true,
        ]);
    }
}

<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\LandedCost;
use App\Models\LandedCostLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LandedCostLine>
 */
class LandedCostLineFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = LandedCostLine::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'landed_cost_id' => LandedCost::factory(),
            'cost_type' => LandedCostLine::COST_TYPE_FREIGHT,
            'description' => 'Biaya angkut pembelian',
            'supplier_id' => null,
            'supplier_bill_id' => null,
            'credit_account_id' => Account::factory(),
            'amount' => '0.00',
            'base_amount' => '0.00',
        ];
    }
}

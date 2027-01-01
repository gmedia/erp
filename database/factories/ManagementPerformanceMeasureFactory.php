<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Company;
use App\Models\ManagementPerformanceMeasure;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ManagementPerformanceMeasure>
 */
class ManagementPerformanceMeasureFactory extends Factory
{
    protected $model = ManagementPerformanceMeasure::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => 'MPM-' . $this->faker->unique()->numerify('###'),
            'name' => 'Adjusted Operating Profit',
            'description' => 'Operating profit adjusted for non-recurring items.',
            'base_subtotal' => ManagementPerformanceMeasure::BASE_OPERATING_PROFIT,
            'adjustments' => [
                [
                    'label' => 'Non-recurring expense adjustment',
                    'sign' => ManagementPerformanceMeasure::SIGN_SUBTRACT,
                    'account_codes' => ['51000'],
                ],
            ],
            'is_active' => true,
            'sort_order' => 0,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}

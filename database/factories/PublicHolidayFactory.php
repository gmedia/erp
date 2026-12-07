<?php

namespace Database\Factories;

use App\Models\PublicHoliday;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PublicHoliday>
 */
class PublicHolidayFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = PublicHoliday::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'holiday_date' => $this->faker->unique()->dateTimeBetween('2027-01-01', '2027-12-31')->format('Y-m-d'),
            'name' => 'Libur Nasional ' . $this->faker->unique()->word(),
            'branch_id' => null,
            'company_id' => 1,
            'is_national' => true,
            'is_cuti_bersama' => false,
            'notes' => null,
        ];
    }
}

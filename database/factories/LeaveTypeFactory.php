<?php

namespace Database\Factories;

use App\Models\LeaveType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeaveType>
 */
class LeaveTypeFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = LeaveType::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => strtoupper($this->faker->unique()->lexify('LV??')),
            'name' => 'Cuti ' . $this->faker->unique()->word(),
            'default_days_per_year' => '12.00',
            'is_paid' => true,
            'requires_attachment' => false,
            'carry_over_max_days' => '0.00',
            'is_active' => true,
        ];
    }
}

<?php

namespace Database\Factories;

use App\Models\WorkShift;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WorkShift>
 */
class WorkShiftFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = WorkShift::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => 'SHF-' . strtoupper($this->faker->unique()->bothify('??##')),
            'name' => 'Shift ' . $this->faker->randomElement(['Reguler', 'Pagi', 'Siang']),
            'start_time' => '08:00:00',
            'end_time' => '17:00:00',
            'break_minutes' => 60,
            'late_grace_minutes' => 15,
            'early_leave_grace_minutes' => 15,
            'is_overnight' => false,
            'is_active' => true,
        ];
    }

    public function overnight(): static
    {
        return $this->state(fn () => [
            'start_time' => '23:00:00',
            'end_time' => '07:00:00',
            'is_overnight' => true,
        ]);
    }
}

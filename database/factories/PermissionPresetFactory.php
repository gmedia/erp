<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\PermissionPreset;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PermissionPreset>
 */
class PermissionPresetFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => $this->faker->unique()->lexify('role_????????'),
            'name' => $this->faker->jobTitle(),
            'description' => null,
            'is_system' => false,
        ];
    }

    public function system(): static
    {
        return $this->state(['company_id' => null, 'is_system' => true]);
    }
}

<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\CustomFieldDefinition;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomFieldDefinition>
 */
class CustomFieldDefinitionFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = CustomFieldDefinition::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'entity' => 'customers',
            'code' => 'no_npwp_' . $this->faker->unique()->numberBetween(1, 99999),
            'label' => 'Nomor NPWP',
            'type' => CustomFieldDefinition::TYPE_TEXT,
            'options' => null,
            'validation' => null,
            'required' => false,
            'is_active' => true,
            'sort_order' => 0,
        ];
    }
}

<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\TaxGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaxGroup>
 */
class TaxGroupFactory extends Factory
{
    protected $model = TaxGroup::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // Perusahaan default seperti BranchFactory; tes lintas perusahaan memberi `company_id` eksplisit.
            'company_id' => fn (): int => Company::query()->orderByDesc('is_default')->orderBy('id')->value('id')
                ?? Company::factory()->create()->id,
            'code' => 'TG-' . strtoupper(fake()->unique()->bothify('????##')),
            'name' => 'Kelompok Pajak ' . fake()->unique()->word(),
            'tax_category' => fake()->randomElement(['vat', 'withholding', 'composite']),
            'description' => fake()->optional()->sentence(),
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }
}

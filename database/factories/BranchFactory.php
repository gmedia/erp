<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Branch>
 */
class BranchFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = Branch::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => $this->faker->city() . ' Branch',
            // Cabang berbagi perusahaan default agar jurnal multi-cabang tidak lintas perusahaan (T4D-PR2).
            // Tes lintas perusahaan memberi `company_id` eksplisit.
            'company_id' => fn (): int => Company::query()->orderByDesc('is_default')->orderBy('id')->value('id')
                ?? Company::factory()->create()->id,
        ];
    }
}

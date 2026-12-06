<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Currency;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Currency>
 */
class CurrencyFactory extends Factory
{
    protected $model = Currency::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => strtoupper(fake()->unique()->lexify('???')),
            'name' => fake()->unique()->randomElement(['Dolar Amerika', 'Dolar Singapura', 'Euro', 'Yen Jepang']),
            'symbol' => fake()->randomElement(['$', '€', '¥', 'S$']),
            'decimal_places' => 2,
            'is_base' => false,
            'is_active' => true,
        ];
    }

    public function base(): static
    {
        return $this->state(fn (): array => [
            'code' => Currency::BASE_IDR,
            'name' => 'Rupiah Indonesia',
            'symbol' => 'Rp',
            'decimal_places' => 2,
            'is_base' => true,
            'is_active' => true,
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }
}

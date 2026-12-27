<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Customer>
 */
class CustomerFactory extends Factory
{
    protected $model = Customer::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fn () => 'pelanggan-' . uniqid() . '@example.com',
            'phone' => fake()->phoneNumber(),
            'address' => fake()->address(),
            'branch_id' => Branch::factory(),
            // Pakai ulang kategori yang ada agar factory tidak menambah kategori di DB yang sudah di-seed.
            'category_id' => fn () => CustomerCategory::query()->orderBy('id')->value('id') ?? CustomerCategory::factory(),
            'status' => fake()->randomElement(['active', 'inactive']),
            'notes' => fake()->optional()->randomElement([
                'Pembayaran lewat transfer bank.',
                'Pengiriman hanya pada jam kerja.',
                'Faktur dikirim ke bagian keuangan.',
            ]),
        ];
    }

    /**
     * Indicate that the customer is active.
     */
    public function active(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'active',
        ]);
    }

    /**
     * Indicate that the customer is inactive.
     */
    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'inactive',
        ]);
    }
}

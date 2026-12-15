<?php

namespace Database\Factories;

use App\Models\FieldSalesVisit;
use App\Models\FieldSalesVisitPhoto;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @extends Factory<FieldSalesVisitPhoto>
 */
class FieldSalesVisitPhotoFactory extends Factory
{
    protected $model = FieldSalesVisitPhoto::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'field_sales_visit_id' => FieldSalesVisit::factory(),
            'path' => 'field-sales-visits/' . date('Y/m') . '/' . Str::lower(Str::random(24)) . '.jpg',
            'original_name' => 'kunjungan-' . date('Ymd') . '-' . fake()->numerify('####') . '.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => fake()->numberBetween(150000, 2500000),
            'taken_at' => Carbon::now(),
            'lat' => fake()->latitude(),
            'lng' => fake()->longitude(),
        ];
    }

    public function forVisit(FieldSalesVisit $visit): static
    {
        return $this->state(fn (): array => [
            'field_sales_visit_id' => $visit->getKey(),
        ]);
    }
}

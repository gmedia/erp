<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\ExchangeRate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ExchangeRate>
 */
class ExchangeRateFactory extends Factory
{
    protected $model = ExchangeRate::class;

    /**
     * Offset hari yang naik setiap pemanggilan, sehingga kombinasi unik per baris tercapai.
     */
    private static function nextDayOffset(): int
    {
        static $sequence = 0;

        return $sequence++;
    }

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => fn (): ?int => Company::query()->orderBy('id')->value('id'),
            'branch_id' => null,
            'from_currency' => 'USD',
            'to_currency' => 'IDR',
            'rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10,
            'rate' => fake()->randomFloat(6, 15000, 16500),
            // Tanggal unik per pemanggilan agar count(n) tidak bentrok dengan exchange_rates_period_unique.
            'effective_from' => now()->subYear()->subDays(self::nextDayOffset())->toDateString(),
            'effective_to' => null,
            'source' => 'Bank Indonesia',
            'notes' => null,
        ];
    }

    public function taxKmk(): static
    {
        return $this->state(fn (): array => ['rate_type' => ExchangeRate::TYPE_TAX_KMK]);
    }

    public function forCurrency(string $code): static
    {
        return $this->state(fn (): array => ['from_currency' => strtoupper($code)]);
    }

    public function forBranch(int $branchId): static
    {
        return $this->state(fn (): array => ['branch_id' => $branchId]);
    }
}

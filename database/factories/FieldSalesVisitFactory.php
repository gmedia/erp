<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\FieldSalesVisit;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<FieldSalesVisit>
 */
class FieldSalesVisitFactory extends Factory
{
    /**
     * @var list<string>
     */
    private const PURPOSES = [
        'Kunjungan rutin pelanggan',
        'Presentasi produk baru',
        'Penagihan piutang jatuh tempo',
        'Survei kebutuhan lokasi gudang',
        'Tindak lanjut penawaran harga',
    ];

    protected $model = FieldSalesVisit::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $checkIn = Carbon::now()->subMinutes(fake()->numberBetween(30, 240));

        return [
            'branch_id' => Branch::factory(),
            'company_id' => fn (): ?int => Company::query()->orderBy('id')->value('id'),
            'sales_user_id' => User::factory(),
            'customer_id' => null,
            'crm_lead_id' => null,
            'check_in_at' => $checkIn,
            'check_in_lat' => fake()->latitude(),
            'check_in_lng' => fake()->longitude(),
            'check_in_accuracy_m' => fake()->randomFloat(2, 3, 30),
            'check_out_at' => null,
            'check_out_lat' => null,
            'check_out_lng' => null,
            'status' => FieldSalesVisit::STATUS_CHECKED_IN,
            'purpose' => fake()->randomElement(self::PURPOSES),
            'notes' => null,
            'consent_given_at' => $checkIn->copy()->subMinutes(2),
            'retention_until' => $checkIn->copy()->addYears(2)->toDateString(),
        ];
    }

    public function checkedIn(): static
    {
        return $this->state(fn (): array => [
            'status' => FieldSalesVisit::STATUS_CHECKED_IN,
            'check_out_at' => null,
            'check_out_lat' => null,
            'check_out_lng' => null,
        ]);
    }

    public function completed(): static
    {
        return $this->state(fn (): array => [
            'status' => FieldSalesVisit::STATUS_COMPLETED,
            'check_out_at' => Carbon::now(),
            'check_out_lat' => fake()->latitude(),
            'check_out_lng' => fake()->longitude(),
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (): array => [
            'status' => FieldSalesVisit::STATUS_CANCELLED,
            'check_out_at' => null,
            'check_out_lat' => null,
            'check_out_lng' => null,
        ]);
    }
}

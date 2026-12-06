<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\CrmActivity;
use App\Models\CrmLead;
use App\Models\CrmOpportunity;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @extends Factory<CrmActivity>
 */
class CrmActivityFactory extends Factory
{
    /**
     * @var list<string>
     */
    private const TITLES = [
        'Panggilan lanjutan kebutuhan kemasan',
        'Rapat kebutuhan armada distribusi',
        'Kirim proposal harga ke calon pelanggan',
        'Kunjungan survei lokasi gudang',
        'Tindak lanjut penawaran minggu ini',
    ];

    protected $model = CrmActivity::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $scheduled = Carbon::now()->addDays(fake()->numberBetween(1, 14))->setTime(9, 0);

        return [
            'ulid' => (string) Str::ulid(),
            'subject_type' => CrmLead::class,
            'subject_id' => fn (): int => CrmLead::factory()->create()->getKey(),
            'type' => fake()->randomElement(CrmActivity::TYPES),
            'status' => CrmActivity::STATUS_PLANNED,
            'title' => fake()->randomElement(self::TITLES),
            'description' => null,
            'scheduled_at' => $scheduled,
            'completed_at' => null,
            'branch_id' => Branch::factory(),
            'assignee_id' => User::factory(),
            'created_by' => null,
        ];
    }

    /**
     * Tempelkan aktivitas ke prospek nyata. Gunakan ini bila subject sudah ada.
     */
    public function forLead(CrmLead $lead): static
    {
        return $this->state(fn (): array => [
            'subject_type' => CrmLead::class,
            'subject_id' => $lead->getKey(),
            'branch_id' => $lead->branch_id,
        ]);
    }

    /**
     * Tempelkan aktivitas ke peluang nyata. Gunakan ini bila subject sudah ada.
     */
    public function forOpportunity(CrmOpportunity $opportunity): static
    {
        return $this->state(fn (): array => [
            'subject_type' => CrmOpportunity::class,
            'subject_id' => $opportunity->getKey(),
            'branch_id' => $opportunity->branch_id,
        ]);
    }
}

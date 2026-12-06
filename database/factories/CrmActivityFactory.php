<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\CrmActivity;
use App\Models\CrmLead;
use App\Models\CrmOpportunity;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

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
            // Subject dibuat lazy: bila state forLead/forOpportunity menimpanya, prospek tambahan
            // (dan cabang + company turunannya) tidak ikut dibuat.
            'subject_type' => CrmLead::class,
            'subject_id' => fn (array $attributes): int => $this->leadFor($attributes)->getKey(),
            'branch_id' => fn (array $attributes): int => $this->leadFor($attributes)->branch_id,
            'company_id' => fn (): ?int => Company::query()->orderBy('id')->value('id'),
            'activity_type' => fake()->randomElement(CrmActivity::TYPES),
            'title' => fake()->randomElement(self::TITLES),
            'description' => null,
            'scheduled_at' => $scheduled,
            'completed_at' => null,
            'status' => CrmActivity::STATUS_PLANNED,
            'assigned_to' => User::factory(),
            'created_by' => null,
        ];
    }

    /**
     * Tempelkan aktivitas ke prospek nyata. `branch_id` disamakan dengan prospek.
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
     * Tempelkan aktivitas ke peluang nyata. `branch_id` disamakan dengan peluang.
     */
    public function forOpportunity(CrmOpportunity $opportunity): static
    {
        return $this->state(fn (): array => [
            'subject_type' => CrmOpportunity::class,
            'subject_id' => $opportunity->getKey(),
            'branch_id' => $opportunity->branch_id,
        ]);
    }

    /**
     * Prospek untuk satu definisi: pakai subject_id yang sudah diberikan, bila tidak ada buat baru.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function leadFor(array $attributes): CrmLead
    {
        $subjectId = $attributes['subject_id'] ?? null;

        if (is_numeric($subjectId)) {
            return CrmLead::query()->findOrFail((int) $subjectId);
        }

        return CrmLead::factory()->create();
    }
}

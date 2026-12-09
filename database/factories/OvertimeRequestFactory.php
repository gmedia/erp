<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\OvertimeRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OvertimeRequest>
 */
class OvertimeRequestFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'request_number' => 'HR-OT-' . $this->faker->unique()->numerify('########'),
            'employee_id' => Employee::factory(),
            'branch_id' => Branch::factory(),
            'company_id' => fn (array $attributes): ?int => Branch::query()->whereKey($attributes['branch_id'])->value('company_id'),
            'overtime_date' => '2026-12-07',
            'start_time' => '17:00:00',
            'end_time' => '20:00:00',
            'is_overnight' => false,
            'day_type' => 'workday',
            'duration_minutes' => 180,
            'multiplier_hours' => '5.50',
            'hourly_divisor_snapshot' => 173,
            'reason' => 'Penyelesaian laporan bulanan',
            'status' => OvertimeRequest::STATUS_DRAFT,
            'is_locked_by_payroll' => false,
            'created_by' => User::factory(),
            'approved_by' => null,
            'approved_at' => null,
            'rejection_reason' => null,
        ];
    }
}

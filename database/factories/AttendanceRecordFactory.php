<?php

namespace Database\Factories;

use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AttendanceRecord>
 */
class AttendanceRecordFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = AttendanceRecord::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'branch_id' => Branch::factory(),
            'company_id' => fn (array $attributes): ?int => Branch::query()->whereKey($attributes['branch_id'])->value('company_id'),
            'work_shift_id' => null,
            'attendance_date' => $this->faker->unique()->dateTimeBetween('2026-01-01', '2026-12-31')->format('Y-m-d'),
            'clock_in_at' => null,
            'clock_out_at' => null,
            'status' => AttendanceRecord::STATUS_PRESENT,
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'work_minutes' => 0,
            'source' => AttendanceRecord::SOURCE_MANUAL,
            'notes' => null,
            'is_locked_by_payroll' => false,
            'created_by' => null,
        ];
    }
}

<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<LeaveRequest>
 */
class LeaveRequestFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = LeaveRequest::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $start = Carbon::parse($this->faker->dateTimeBetween('2026-01-05', '2026-11-20'));

        return [
            'request_number' => 'HR-LV-' . str_pad((string) $this->faker->unique()->numberBetween(1, 999999), 6, '0', STR_PAD_LEFT),
            'employee_id' => Employee::factory(),
            'branch_id' => Branch::factory(),
            'company_id' => null,
            'leave_type_id' => LeaveType::factory(),
            'start_date' => $start->toDateString(),
            'end_date' => $start->toDateString(),
            'total_days' => '1.00',
            'is_half_day' => false,
            'reason' => 'Keperluan keluarga',
            'attachment_path' => null,
            'status' => LeaveRequest::STATUS_DRAFT,
            'is_locked_by_payroll' => false,
            'created_by' => null,
        ];
    }
}

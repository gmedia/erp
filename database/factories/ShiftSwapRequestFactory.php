<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Employee;
use App\Models\ShiftSwapRequest;
use App\Models\WorkShift;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ShiftSwapRequest>
 */
class ShiftSwapRequestFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'requester_employee_id' => Employee::factory(),
            'target_employee_id' => Employee::factory(),
            'work_date' => now()->addDays(3)->toDateString(),
            'requester_shift_id' => WorkShift::factory(),
            'target_shift_id' => WorkShift::factory(),
            'status' => ShiftSwapRequest::STATUS_PENDING,
            'reason' => 'Keperluan keluarga.',
            'decided_by_user_id' => null,
            'decided_at' => null,
        ];
    }
}

<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\ProjectTimesheet;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @extends Factory<ProjectTimesheet>
 */
class ProjectTimesheetFactory extends Factory
{
    protected $model = ProjectTimesheet::class;

    /**
     * Default: timesheet draft kosong minggu ini untuk karyawan dengan penempatan aktif.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $monday = Carbon::now()->startOfWeek(Carbon::MONDAY);

        return [
            'timesheet_number' => 'TS-' . $monday->format('Y') . '-' . strtoupper(Str::random(8)),
            'branch_id' => Branch::factory(),
            'company_id' => fn (array $attributes): ?int => Branch::query()->whereKey($attributes['branch_id'])->value('company_id'),
            'employee_id' => fn (array $attributes): int => tap(Employee::factory()->create(), fn (Employee $employee) => Employment::factory()->create([
                'employee_id' => $employee->id,
                'company_id' => Branch::query()->whereKey($attributes['branch_id'])->value('company_id'),
                'branch_id' => $attributes['branch_id'],
                'is_current' => true,
            ]))->id,
            'week_start_date' => $monday->toDateString(),
            'week_end_date' => $monday->copy()->addDays(6)->toDateString(),
            'status' => ProjectTimesheet::STATUS_DRAFT,
        ];
    }
}

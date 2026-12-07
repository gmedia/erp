<?php

namespace App\Actions\Projects;

use App\Models\Employee;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ProjectTask;
use App\Models\ProjectTimesheet;
use App\Support\Database\TransactionRetrier;
use App\Support\Projects\ProjectTimesheetHrmValidator;
use App\Support\Treasury\EmployeeBranchScope;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Menyimpan timesheet proyek mingguan (create/update) dalam satu transaksi (T4C-PR2, #1083).
 *
 * - Minggu: `week_start_date` wajib Senin, `week_end_date` = +6 hari; satu timesheet per karyawan per minggu.
 * - Baris: tanggal dalam minggu, jam > 0, total harian <= 24, tugas milik proyek, proyek satu perusahaan
 *   dengan karyawan dan berada dalam cakupan cabang pemanggil.
 * - Tarif disalin (snapshot) dari ProjectMember aktif; nominal dihitung BCMath murni.
 * - Pemeriksaan HRM (cuti/absensi) hanya membaca; lihat ProjectTimesheetHrmValidator.
 */
class SaveProjectTimesheetAction
{
    public function __construct(
        private readonly GenerateProjectTimesheetNumberAction $numbers,
        private readonly ProjectTimesheetHrmValidator $hrm,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function create(Employee $employee, array $validated, ?int $allowedBranchId): ProjectTimesheet
    {
        $employment = EmployeeBranchScope::currentEmploymentOrFail((int) $employee->id);
        $companyId = EmployeeBranchScope::companyIdOf($employment);
        $branchId = (int) $employment->branch_id;
        $weekStart = $this->resolveWeekStart((string) $validated['week_start_date']);

        $this->assertWeekFree((int) $employee->id, $weekStart, null);

        try {
            return TransactionRetrier::run(function () use ($employee, $validated, $allowedBranchId, $companyId, $branchId, $weekStart): ProjectTimesheet {
                $entries = $this->prepareEntries($employee, $validated['entries'], $weekStart, $companyId, $allowedBranchId);

                $timesheet = ProjectTimesheet::query()->create([
                    'timesheet_number' => $this->numbers->execute($branchId, Carbon::now(), $companyId),
                    'company_id' => $companyId,
                    'branch_id' => $branchId,
                    'employee_id' => $employee->id,
                    'week_start_date' => $weekStart->toDateString(),
                    'week_end_date' => $weekStart->copy()->addDays(6)->toDateString(),
                    'status' => ProjectTimesheet::STATUS_DRAFT,
                    'notes' => $validated['notes'] ?? null,
                    'created_by' => Auth::id(),
                ]);

                $this->syncEntries($timesheet, $entries, $validated);

                return $timesheet->refresh()->load(ProjectTimesheet::RESOURCE_RELATIONS);
            }, 'concurrency.conflict');
        } catch (Throwable $exception) {
            // Balapan dua permintaan pada kunci unik (karyawan, minggu) dijawab 422, bukan 500.
            throw $this->isDuplicateWeekViolation($exception) ? $this->duplicateWeek() : $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function update(ProjectTimesheet $timesheet, array $validated, ?int $allowedBranchId): ProjectTimesheet
    {
        try {
            return TransactionRetrier::run(function () use ($timesheet, $validated, $allowedBranchId): ProjectTimesheet {
                /** @var ProjectTimesheet $locked */
                $locked = ProjectTimesheet::query()->whereKey($timesheet->id)->lockForUpdate()->firstOrFail();

                ProjectTimesheetWorkflowAction::assertEditable($locked);

                // Update metadata saja (mis. notes): ID baris dan snapshot tarif tersimpan tidak disentuh.
                if (! array_key_exists('entries', $validated) && ! array_key_exists('week_start_date', $validated) && ! array_key_exists('strict_attendance', $validated)) {
                    if (array_key_exists('notes', $validated)) {
                        $locked->update(['notes' => $validated['notes']]);
                    }

                    return $locked->refresh()->load(ProjectTimesheet::RESOURCE_RELATIONS);
                }

                $employee = Employee::query()->findOrFail($locked->employee_id);
                $weekStart = $this->resolveWeekStart(array_key_exists('week_start_date', $validated)
                    ? (string) $validated['week_start_date']
                    : $locked->week_start_date->toDateString());

                $this->assertWeekFree((int) $employee->id, $weekStart, (int) $locked->id);

                $payload = $validated['entries'] ?? $locked->entries()->get()->map(fn ($entry): array => [
                    'project_id' => $entry->project_id,
                    'project_task_id' => $entry->project_task_id,
                    'work_date' => $entry->work_date->toDateString(),
                    'hours' => (string) $entry->hours,
                    'is_billable' => (bool) $entry->is_billable,
                    'description' => $entry->description,
                ])->all();

                $entries = $this->prepareEntries($employee, $payload, $weekStart, $locked->company_id, $allowedBranchId);

                $locked->update([
                    'week_start_date' => $weekStart->toDateString(),
                    'week_end_date' => $weekStart->copy()->addDays(6)->toDateString(),
                    'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $locked->notes,
                ]);

                $this->syncEntries($locked, $entries, $validated);

                return $locked->refresh()->load(ProjectTimesheet::RESOURCE_RELATIONS);
            }, 'concurrency.conflict');
        } catch (Throwable $exception) {
            // Balapan dua permintaan pada kunci unik (karyawan, minggu) dijawab 422, bukan 500.
            throw $this->isDuplicateWeekViolation($exception) ? $this->duplicateWeek() : $exception;
        }
    }

    private function resolveWeekStart(string $value): Carbon
    {
        $date = Carbon::createFromFormat('!Y-m-d', $value);

        if (! $date instanceof Carbon || $date->dayOfWeekIso !== 1) {
            throw ValidationException::withMessages(['week_start_date' => [__('project_timesheet.week_start_not_monday')]]);
        }

        return $date;
    }

    private function assertWeekFree(int $employeeId, Carbon $weekStart, ?int $ignoreId): void
    {
        $exists = ProjectTimesheet::query()
            ->where('employee_id', $employeeId)
            ->whereDate('week_start_date', $weekStart->toDateString())
            ->when($ignoreId !== null, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->exists();

        if ($exists) {
            throw $this->duplicateWeek();
        }
    }

    private function isDuplicateWeekViolation(Throwable $exception): bool
    {
        return $exception instanceof UniqueConstraintViolationException
            && str_contains($exception->getMessage(), 'project_timesheets_employee_week_unique');
    }

    private function duplicateWeek(): ValidationException
    {
        return ValidationException::withMessages(['week_start_date' => [__('project_timesheet.duplicate_week')]]);
    }

    /**
     * Validasi lintas-baris + snapshot tarif. Hasil: baris siap simpan (tanpa project_timesheet_id).
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function prepareEntries(Employee $employee, array $rows, Carbon $weekStart, ?int $companyId, ?int $allowedBranchId): array
    {
        $weekEnd = $weekStart->copy()->addDays(6)->toDateString();
        $projects = $this->loadProjects($rows, $companyId, $allowedBranchId);
        $tasks = ProjectTask::query()
            ->whereIn('id', array_filter(array_map(fn (array $row): mixed => $row['project_task_id'] ?? null, $rows)))
            ->pluck('project_id', 'id');
        $members = ProjectMember::query()
            ->where('employee_id', $employee->id)
            ->where('is_active', true)
            ->whereIn('project_id', $projects->keys())
            ->get()
            ->keyBy('project_id');

        $daily = [];
        $prepared = [];

        foreach (array_values($rows) as $index => $row) {
            $project = $projects->get((int) $row['project_id']);
            $taskId = isset($row['project_task_id']) ? (int) $row['project_task_id'] : null;
            $workDate = (string) $row['work_date'];
            $hours = bcadd((string) $row['hours'], '0', 2);

            if ($project === null) {
                throw ValidationException::withMessages(["entries.{$index}.project_id" => [__('project_timesheet.project_invalid')]]);
            }

            if ($workDate < $weekStart->toDateString() || $workDate > $weekEnd) {
                throw ValidationException::withMessages(["entries.{$index}.work_date" => [__('project_timesheet.entry_date_outside_week')]]);
            }

            if (bccomp($hours, '0', 2) <= 0 || bccomp($hours, '24', 2) > 0) {
                throw ValidationException::withMessages(["entries.{$index}.hours" => [__('project_timesheet.hours_invalid')]]);
            }

            if ($taskId !== null && (int) ($tasks->get($taskId) ?? 0) !== (int) $project->id) {
                throw ValidationException::withMessages(["entries.{$index}.project_task_id" => [__('project_timesheet.task_project_mismatch')]]);
            }

            $daily[$workDate] = bcadd($daily[$workDate] ?? '0.00', $hours, 2);

            if (bccomp($daily[$workDate], '24', 2) > 0) {
                throw ValidationException::withMessages(["entries.{$index}.hours" => [__('project_timesheet.daily_hours_exceeded')]]);
            }

            $member = $members->get((int) $project->id);
            $isBillable = ! array_key_exists('is_billable', $row) || $row['is_billable'] === null ? true : (bool) $row['is_billable'];
            $costRate = $member instanceof ProjectMember ? bcadd((string) $member->hourly_cost_rate, '0', 2) : '0.00';
            $billRate = $member instanceof ProjectMember ? bcadd((string) $member->hourly_bill_rate, '0', 2) : '0.00';

            $prepared[] = [
                'project_id' => (int) $project->id,
                'project_task_id' => $taskId,
                'work_date' => $workDate,
                'hours' => $hours,
                'is_billable' => $isBillable,
                'hourly_cost_rate' => $costRate,
                'hourly_bill_rate' => $billRate,
                'cost_amount' => bcmul($hours, $costRate, 2),
                'billable_amount' => $isBillable ? bcmul($hours, $billRate, 2) : '0.00',
                'description' => $row['description'] ?? null,
            ];
        }

        return $prepared;
    }

    /**
     * Proyek harus ada, satu perusahaan dengan karyawan, dan di dalam cakupan cabang pemanggil.
     * Tidak ada/di luar cakupan dijawab dengan pesan yang sama (anti-oracle).
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return Collection<int, Project>
     */
    private function loadProjects(array $rows, ?int $companyId, ?int $allowedBranchId)
    {
        $ids = array_values(array_unique(array_map(fn (array $row): int => (int) $row['project_id'], $rows)));

        return Project::query()
            ->whereIn('id', $ids)
            ->when($companyId !== null, fn ($query) => $query->where(fn ($sub) => $sub->whereNull('company_id')->orWhere('company_id', $companyId)))
            ->when($allowedBranchId !== null, fn ($query) => $query->where('branch_id', $allowedBranchId))
            ->get()
            ->keyBy('id');
    }

    /**
     * Ganti seluruh baris, perbarui total, lalu jalankan pemeriksaan HRM (baca saja).
     *
     * @param  list<array<string, mixed>>  $entries
     * @param  array<string, mixed>  $validated
     */
    private function syncEntries(ProjectTimesheet $timesheet, array $entries, array $validated): void
    {
        DB::transaction(function () use ($timesheet, $entries, $validated): void {
            $timesheet->entries()->delete();

            $totalHours = '0.00';
            $billableHours = '0.00';
            $cost = '0.00';
            $billable = '0.00';

            foreach ($entries as $entry) {
                $timesheet->entries()->create($entry);

                $totalHours = bcadd($totalHours, $entry['hours'], 2);
                $cost = bcadd($cost, $entry['cost_amount'], 2);
                $billable = bcadd($billable, $entry['billable_amount'], 2);

                if ($entry['is_billable']) {
                    $billableHours = bcadd($billableHours, $entry['hours'], 2);
                }
            }

            $timesheet->update([
                'total_hours' => $totalHours,
                'total_billable_hours' => $billableHours,
                'total_cost_amount' => $cost,
                'total_billable_amount' => $billable,
            ]);

            $strict = ProjectTimesheetHrmValidator::strictMode(isset($validated['strict_attendance']) ? (bool) $validated['strict_attendance'] : null);
            $this->hrm->applyToEntries($timesheet, $strict);
        });
    }
}

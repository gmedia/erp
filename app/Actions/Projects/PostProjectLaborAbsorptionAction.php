<?php

namespace App\Actions\Projects;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Exceptions\ApiErrorException;
use App\Models\Project;
use App\Models\ProjectTimesheet;
use App\Support\Accounting\DepartmentPostingRule;
use App\Support\Database\TransactionRetrier;
use App\Support\Treasury\TreasuryPeriodGuard;

/**
 * Penyerapan biaya tenaga kerja timesheet proyek ke biaya langsung proyek (T4C-PR3a, #1105).
 *
 * Gaji sudah dibebankan oleh payroll ke 52100 (Salaries & Wages Expense). Aksi ini TIDAK menambah
 * beban perusahaan, hanya mereklasifikasi bagian jam proyek:
 *   Dr 51300 Project Direct Cost  (per proyek/tugas, dengan tag project_id + project_task_id)
 *   Cr 52100 Salaries & Wages     (setting `project_labor_absorption_account_id`, per departemen)
 * Beban bersih tidak berubah, sedangkan P&L proyek mencatat direct labor penuh.
 *
 * Idempoten dan atomik: baris timesheet dikunci (`lockForUpdate`) di dalam TransactionRetrier, lalu
 * `labor_absorption_journal_entry_id` (unik) diperiksa ulang; panggilan kedua -> 422. Semua hitungan BCMath.
 */
class PostProjectLaborAbsorptionAction
{
    private const SCALE = 2;

    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly AssertPeriodOpenForPostingAction $periodGuard,
        private readonly ResolveControlAccountAction $controlAccounts,
    ) {}

    public function execute(ProjectTimesheet $timesheet, ?string $entryDate = null): ProjectTimesheet
    {
        return TransactionRetrier::run(function () use ($timesheet, $entryDate): ProjectTimesheet {
            /** @var ProjectTimesheet $locked */
            $locked = ProjectTimesheet::query()->whereKey($timesheet->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== ProjectTimesheet::STATUS_APPROVED) {
                throw ApiErrorException::translated(422, 'project_labor.not_approved', 'project_labor.not_approved');
            }

            if ($locked->labor_absorption_journal_entry_id !== null) {
                throw ApiErrorException::translated(422, 'project_labor.already_absorbed', 'project_labor.already_absorbed');
            }

            $date = $entryDate ?? $locked->week_end_date->toDateString();
            TreasuryPeriodGuard::assertOpen(
                $this->periodGuard,
                $date,
                $locked->company_id !== null ? (int) $locked->company_id : null,
                $locked->branch_id !== null ? (int) $locked->branch_id : null,
            );

            $groups = $this->costGroups($locked);

            if ($groups === []) {
                throw ApiErrorException::translated(422, 'project_labor.nothing_to_absorb', 'project_labor.nothing_to_absorb');
            }

            $journal = $this->createJournalEntry->execute([
                'entry_date' => $date,
                'reference' => $locked->timesheet_number,
                'description' => 'Serapan tenaga kerja proyek ' . $locked->timesheet_number,
                'status' => 'posted',
                'journal_type' => 'system',
                'source_type' => ProjectTimesheet::class,
                'source_id' => $locked->id,
                'branch_id' => $locked->branch_id,
                'company_id' => $locked->company_id,
                'lines' => $this->journalLines($locked, $groups, $date),
            ]);

            $locked->forceFill([
                'labor_absorption_journal_entry_id' => $journal->id,
                'labor_absorbed_at' => now(),
            ])->save();

            return $locked->refresh()->load(ProjectTimesheet::RESOURCE_RELATIONS);
        }, 'concurrency.conflict');
    }

    /**
     * Total biaya per pasangan proyek + tugas (BCMath). Baris bernilai nol dilewati.
     *
     * @return array<string, array{project_id: int, project_task_id: int|null, amount: string}>
     */
    private function costGroups(ProjectTimesheet $timesheet): array
    {
        $groups = [];

        foreach ($timesheet->entries()->get() as $entry) {
            $amount = (string) $entry->cost_amount;

            if (bccomp($amount, '0.00', self::SCALE) <= 0) {
                continue;
            }

            $key = $entry->project_id . '|' . ($entry->project_task_id ?? '');
            $groups[$key] ??= [
                'project_id' => (int) $entry->project_id,
                'project_task_id' => $entry->project_task_id !== null ? (int) $entry->project_task_id : null,
                'amount' => '0.00',
            ];
            $groups[$key]['amount'] = bcadd($groups[$key]['amount'], $amount, self::SCALE);
        }

        return $groups;
    }

    /**
     * @param  array<string, array{project_id: int, project_task_id: int|null, amount: string}>  $groups
     * @return list<array<string, mixed>>
     */
    private function journalLines(ProjectTimesheet $timesheet, array $groups, string $entryDate): array
    {
        $coaVersionId = $this->controlAccounts->resolveVersion($entryDate)->id;
        $directCost = $this->controlAccounts->resolveSettingAccount('project_direct_cost_account_id', '51300', $coaVersionId);
        $absorption = $this->controlAccounts->resolveSettingAccount('project_labor_absorption_account_id', '52100', $coaVersionId);

        // Akun direct cost wajib beban dan berbeda dari akun serapan; selain itu reklasifikasi tidak bermakna.
        if ($directCost->type !== 'expense' || (int) $directCost->id === (int) $absorption->id) {
            throw ApiErrorException::translated(422, 'project_labor.invalid_accounts', 'project_labor.invalid_accounts');
        }

        $employeeDepartmentId = $timesheet->employee?->currentEmployment?->department_id;
        $projectDepartments = Project::query()
            ->whereIn('id', array_values(array_unique(array_column($groups, 'project_id'))))
            ->pluck('department_id', 'id');

        $lines = [];
        $creditByDepartment = [];

        foreach ($groups as $group) {
            $departmentId = $projectDepartments[$group['project_id']] ?? $employeeDepartmentId;
            $debitDepartment = DepartmentPostingRule::resolve(
                $departmentId !== null ? (int) $departmentId : null,
                $directCost->type,
            );

            $lines[] = [
                'account_id' => $directCost->id,
                'branch_id' => $timesheet->branch_id,
                'department_id' => $debitDepartment,
                'project_id' => $group['project_id'],
                'project_task_id' => $group['project_task_id'],
                'debit' => $group['amount'],
                'credit' => '0.00',
                'memo' => $timesheet->timesheet_number,
            ];

            $creditDepartment = DepartmentPostingRule::resolve(
                $employeeDepartmentId !== null ? (int) $employeeDepartmentId : null,
                $absorption->type,
            );
            $creditKey = (string) ($creditDepartment ?? '');
            $creditByDepartment[$creditKey] = [
                'department_id' => $creditDepartment,
                'amount' => bcadd($creditByDepartment[$creditKey]['amount'] ?? '0.00', $group['amount'], self::SCALE),
            ];
        }

        foreach ($creditByDepartment as $credit) {
            $lines[] = [
                'account_id' => $absorption->id,
                'branch_id' => $timesheet->branch_id,
                'department_id' => $credit['department_id'],
                'debit' => '0.00',
                'credit' => $credit['amount'],
                'memo' => $timesheet->timesheet_number,
            ];
        }

        return $lines;
    }
}

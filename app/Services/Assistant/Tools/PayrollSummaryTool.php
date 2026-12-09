<?php

namespace App\Services\Assistant\Tools;

use App\Models\PayrollRun;
use App\Models\User;
use App\Services\Assistant\Tools\Concerns\ResolvesAssistantBranchScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Tool F1 Asisten: ringkasan payroll (agregat murni, read-only; T3A-PR6, #1064).
 *
 * Hanya membaca total pada tabel `payroll_runs` (jumlah run, karyawan, bruto, PPh 21, BPJS, gaji bersih)
 * per cabang, periode, status, dan jenis run. TIDAK pernah menyentuh `payroll_items`, sehingga nama
 * karyawan, gaji individu, NIK, NPWP, BPJS individu, dan rekening tidak mungkin ikut keluar (UU PDP).
 * Penjumlahan memakai BCMath (tanpa `(float)`).
 */
final class PayrollSummaryTool extends AbstractAssistantTool
{
    use ResolvesAssistantBranchScope;

    private const TOTAL_FIELDS = [
        'employee_count',
        'total_gross',
        'total_tax_pph21',
        'total_bpjs_employer',
        'total_bpjs_employee',
        'total_net_pay',
    ];

    public function name(): string
    {
        return 'payroll_summary';
    }

    public function description(): string
    {
        return 'Summarize payroll runs for one year, optionally one month, branch and run type: number of runs, '
            . 'run statuses, employee count, total gross, PPh 21, employer/employee BPJS and net pay. '
            . 'Top-level run_count and totals exclude cancelled and reversed runs (their replacement run would otherwise be '
            . 'counted twice); by_period still lists every status. '
            . 'Returns aggregates only, never employee names, individual salaries or identities.';
    }

    public function permissionsAny(): array
    {
        return ['hr_payroll'];
    }

    public function scopeMode(): string
    {
        return 'branch';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'year' => [
                    'type' => 'integer',
                    'minimum' => 2000,
                    'maximum' => 2100,
                    'description' => 'Payroll period year. Defaults to the current year.',
                ],
                'month' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 12,
                    'description' => 'Payroll period month (1-12). Omit to summarize the whole year.',
                ],
                'run_type' => [
                    'type' => 'string',
                    'enum' => PayrollRun::RUN_TYPES,
                    'description' => 'Run type filter: regular, thr, bonus or off_cycle.',
                ],
                'branch_id' => $this->branchIdProperty(),
            ],
        ];
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $this->validateArguments($args);

        $branchId = $this->resolveStrictBranch($user, isset($args['branch_id']) ? (int) $args['branch_id'] : null);
        $year = isset($args['year']) ? (int) $args['year'] : (int) now()->year;
        $month = isset($args['month']) ? (int) $args['month'] : null;
        $runType = isset($args['run_type']) ? (string) $args['run_type'] : null;

        $runs = PayrollRun::query()
            ->tap(fn (Builder $q) => $this->scopeToUserCompany($q, $user, 'payroll_runs.company_id'))
            ->when($branchId !== null, fn (Builder $q) => $q->where('branch_id', $branchId))
            ->where('period_year', $year)
            ->when($month !== null, fn (Builder $q) => $q->where('period_month', $month))
            ->when($runType !== null, fn (Builder $q) => $q->where('run_type', $runType))
            ->orderBy('period_month')
            ->orderBy('id')
            ->get(['id', 'period_month', 'run_type', 'status', ...self::TOTAL_FIELDS]);

        $periods = $runs
            ->groupBy(fn (PayrollRun $run): string => $run->period_month . '|' . $run->run_type . '|' . $run->status)
            ->map(fn ($group): array => [
                'month' => (int) $group->first()->period_month,
                'run_type' => (string) $group->first()->run_type,
                'status' => (string) $group->first()->status,
                'run_count' => $group->count(),
                ...$this->sumTotals($group),
            ])
            ->values()
            ->all();

        // Run cancelled/reversed melepas slot periode dan digantikan run baru; menjumlahkannya
        // akan menggandakan total. Rejected tetap dihitung: masih memegang slot dan belum tergantikan.
        $activeRuns = $runs->reject(
            fn (PayrollRun $run): bool => in_array($run->status, PayrollRun::SLOT_RELEASING_STATUSES, true),
        );

        $data = [
            'period' => ['year' => $year, 'month' => $month],
            'branch_id' => $branchId,
            'run_type' => $runType,
            'run_count' => $activeRuns->count(),
            'totals' => $this->sumTotals($activeRuns),
            'by_period' => $periods,
        ];

        return new ToolInvocationResult(
            data: $data,
            rowCount: count($periods),
            redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
        );
    }

    /**
     * Jumlah BCMath exact atas kolom total run.
     *
     * @param  iterable<int, PayrollRun>  $runs
     * @return array{employee_count: int, total_gross: string, total_tax_pph21: string, total_bpjs_employer: string, total_bpjs_employee: string, total_net_pay: string}
     */
    private function sumTotals(iterable $runs): array
    {
        $employees = 0;
        $sums = array_fill_keys(array_slice(self::TOTAL_FIELDS, 1), '0.00');

        foreach ($runs as $run) {
            $employees += (int) $run->employee_count;

            foreach ($sums as $field => $sum) {
                $sums[$field] = bcadd($sum, (string) $run->getAttribute($field), 2);
            }
        }

        return ['employee_count' => $employees, ...$sums];
    }

    /**
     * ToolRegistry hanya mengecek tipe dasar; rentang, boolean, dan enum divalidasi di sini agar tidak 500.
     *
     * @param  array<string, mixed>  $args
     *
     * @throws ValidationException
     */
    private function validateArguments(array $args): void
    {
        $this->assertPositiveBranchId($args);

        $validator = Validator::make($args, [
            'year' => ['sometimes', 'nullable', 'integer', 'between:2000,2100'],
            'month' => ['sometimes', 'nullable', 'integer', 'between:1,12'],
            'run_type' => ['sometimes', 'nullable', 'string', Rule::in(PayrollRun::RUN_TYPES)],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }
    }
}

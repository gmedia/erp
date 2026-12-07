<?php

namespace App\Actions\Hr;

use App\Exceptions\ApiErrorException;
use App\Models\Employment;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Services\Hr\PayrollAmounts;
use App\Services\Hr\PayrollItemCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Menghitung (ulang) payroll run (T3A-PR5a, #1055).
 *
 * Seluruhnya di satu transaksi dengan `lockForUpdate()` pada run. Hanya `draft|calculated|rejected`.
 * Hitung ulang: kunci absensi/lembur/cuti lama dibuka, item lama dihapus, lalu dihitung dan dikunci kembali.
 * Karyawan tanpa profil HR menggagalkan seluruh perhitungan (fail-closed, tidak ada gaji terlewat diam-diam).
 */
class CalculatePayrollRunAction
{
    public function __construct(
        private readonly PayrollItemCalculator $calculator,
        private readonly PayrollRunSourceLocks $locks,
    ) {}

    public function execute(PayrollRun $run): PayrollRun
    {
        return DB::transaction(function () use ($run): PayrollRun {
            $locked = PayrollRun::query()->lockForUpdate()->findOrFail($run->getKey());

            if (! in_array($locked->status, PayrollRun::CALCULABLE_STATUSES, true)) {
                throw ApiErrorException::translated(422, 'hr.payroll_run_invalid_status', 'hr.payroll_run_invalid_status');
            }

            $this->locks->unlock($locked);
            $locked->items()->delete();

            $employeeIds = [];
            $sources = ['attendance' => [], 'overtime' => [], 'leave' => []];

            foreach ($this->employments($locked) as $employment) {
                $profile = $employment->employee->hrProfile;

                if ($profile === null) {
                    throw ApiErrorException::translated(422, 'hr.payroll_profile_missing', 'hr.payroll_profile_missing', [
                        'employee' => $employment->employee->name,
                    ]);
                }

                $result = $this->calculator->calculate($locked, $employment, $profile);

                $item = PayrollItem::query()->create(array_merge($result['attributes'], [
                    'payroll_run_id' => $locked->id,
                    'employee_id' => $employment->employee_id,
                    'branch_id' => $locked->branch_id,
                    'department_id' => $employment->department_id,
                    'company_id' => $locked->company_id,
                    'coretax_export_status' => 'pending',
                ]));
                $item->lines()->createMany($result['lines']);

                $employeeIds[] = (int) $employment->employee_id;

                foreach (array_keys($sources) as $kind) {
                    $sources[$kind] = [...$sources[$kind], ...$result['sources'][$kind]];
                }
            }

            $this->locks->lock($locked, $sources);

            $locked->update(array_merge($this->totals($locked), [
                'status' => PayrollRun::STATUS_CALCULATED,
                'calculated_at' => now(),
                'employee_count' => count($employeeIds),
            ]));

            return $locked->refresh();
        });
    }

    /**
     * Karyawan aktif di cabang pada periode, ditambah yang masa kerjanya berakhir pada bulan periode.
     * Satu penempatan per karyawan: yang aktif (`is_current`) terbaru lebih dulu, bukan penempatan lama yang sudah selesai.
     *
     * @return Collection<int, Employment>
     */
    private function employments(PayrollRun $run): Collection
    {
        $start = CarbonImmutable::create($run->period_year, $run->period_month, 1)->startOfDay();
        $end = $start->endOfMonth();

        return Employment::query()
            ->with(['employee.hrProfile'])
            ->where('branch_id', $run->branch_id)
            ->whereDate('hire_date', '<=', $end->toDateString())
            ->where(function ($query) use ($start, $end): void {
                $query->where(function ($active) use ($start): void {
                    $active->where('is_current', true)
                        ->where(function ($open) use ($start): void {
                            $open->whereNull('termination_date')
                                ->orWhereDate('termination_date', '>=', $start->toDateString());
                        });
                })->orWhereBetween('termination_date', [$start->toDateString(), $end->toDateString()]);
            })
            ->orderByDesc('is_current')
            ->orderByDesc('id')
            ->get()
            ->unique('employee_id')
            ->values();
    }

    /**
     * @return array<string, string>
     */
    private function totals(PayrollRun $run): array
    {
        $totals = [
            'total_gross' => '0.00',
            'total_tax_pph21' => '0.00',
            'total_bpjs_employer' => '0.00',
            'total_bpjs_employee' => '0.00',
            'total_deductions' => '0.00',
            'total_net_pay' => '0.00',
        ];

        foreach ($run->items()->get() as $item) {
            $totals['total_gross'] = PayrollAmounts::add($totals['total_gross'], $item->gross_income);
            $totals['total_tax_pph21'] = PayrollAmounts::add($totals['total_tax_pph21'], $item->pph21_amount);
            $totals['total_bpjs_employer'] = PayrollAmounts::add(
                $totals['total_bpjs_employer'],
                $item->bpjs_jkk_employer,
                $item->bpjs_jkm_employer,
                $item->bpjs_jkn_employer,
                $item->bpjs_jht_employer,
                $item->bpjs_jp_employer,
            );
            $totals['total_bpjs_employee'] = PayrollAmounts::add(
                $totals['total_bpjs_employee'],
                $item->bpjs_jkn_employee,
                $item->bpjs_jht_employee,
                $item->bpjs_jp_employee,
            );
            $totals['total_deductions'] = PayrollAmounts::add($totals['total_deductions'], $item->other_deductions);
            $totals['total_net_pay'] = PayrollAmounts::add($totals['total_net_pay'], $item->net_pay);
        }

        return $totals;
    }
}

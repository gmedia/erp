<?php

namespace App\Services\Hr;

use App\Models\AttendanceRecord;
use App\Models\EmployeeHrProfile;
use App\Models\EmployeeSalaryComponent;
use App\Models\Employment;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\PayrollItem;
use App\Models\PayrollItemLine;
use App\Models\PayrollRun;
use App\Models\Pph21PtkpConfig;
use App\Support\Privacy\PiiMasker;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Menghitung satu item payroll (satu karyawan) tanpa menulis ke database (T3A-PR5a, #1055).
 *
 * - Murni BCMath, tanpa `(float)`. Stateless (aman untuk Octane).
 * - Jan-Nov memakai PPh 21 TER; semua run type (regular, THR, bonus, off-cycle) menerapkan TER inkremental
 *   (TER(prior + ini) - TER(prior)) atas penghasilan kena pajak run terhitung lain pada bulan yang sama.
 *   Desember atau bulan terminasi memakai true-up Pasal 17 dengan YTD dari run sebelumnya pada tahun yang sama (hasil negatif =
 *   lebih bayar, menambah net_pay).
 * - Upah harian cuti tanpa gaji/absen = gaji pokok / 22 hari kerja (konstanta, tidak diubah per run).
 * - Run THR bertanggal hari raya: komponen THR berisi satu bulan upah dan dibayar menurut masa kerja
 *   ({@see ThrEntitlement}). Tanpa tanggal itu, nilainya dibayar apa adanya.
 */
class PayrollItemCalculator
{
    public const WORKING_DAYS_PER_MONTH = '22';

    public const BASIC_SALARY_CODE = 'BASIC_SALARY';

    public const THR_CODE = 'THR';

    public const BONUS_CODE = 'BONUS';

    public function __construct(
        private readonly BpjsCalculator $bpjs,
        private readonly Pph21TerCalculator $pph21,
        private readonly ThrEntitlement $thr,
    ) {}

    /**
     * `sources` memuat ID baris absensi, lembur, dan cuti yang persis dikonsumsi (sudah di-`lockForUpdate()`
     * di transaksi pemanggil) agar pengunci sumber hanya mengunci baris yang benar-benar dibayar.
     *
     * @return array{
     *     attributes: array<string, mixed>,
     *     lines: list<array<string, mixed>>,
     *     sources: array{attendance: list<int>, overtime: list<int>, leave: list<int>}
     * }
     */
    public function calculate(PayrollRun $run, Employment $employment, EmployeeHrProfile $profile): array
    {
        $start = CarbonImmutable::create($run->period_year, $run->period_month, 1)->startOfDay();
        $end = $start->endOfMonth();
        $asOf = $end->toDateString();
        $isRegular = $run->run_type === PayrollRun::TYPE_REGULAR;
        $employeeId = (int) $employment->employee_id;

        $lines = [];
        $amounts = $this->aggregateComponents($run, $employment, $start, $end, $lines);

        $sources = ['attendance' => [], 'overtime' => [], 'leave' => []];
        $overtime = ['amount' => '0.00', 'hours' => '0.00'];
        $unpaidDays = '0.00';
        $unpaidDeduction = '0.00';

        if ($isRegular) {
            $overtime = $this->overtime($run, $employeeId, $start, $end, $amounts['overtime_wage'], $sources['overtime']);
            $unpaidDays = $this->unpaidLeaveDays($run, $employeeId, $start, $end, $sources);
            $unpaidDeduction = bcdiv(bcmul($amounts['base_salary'], $unpaidDays, 6), self::WORKING_DAYS_PER_MONTH, PayrollAmounts::SCALE);

            // Potongan tidak boleh melebihi gaji pokok (cuti/absen berlebih tidak membuat bruto negatif).
            if (bccomp($unpaidDeduction, $amounts['base_salary'], PayrollAmounts::SCALE) === 1) {
                $unpaidDeduction = PayrollAmounts::money($amounts['base_salary']);
            }
        }

        if (PayrollAmounts::isPositive($overtime['amount'])) {
            $lines[] = $this->line(null, 'OVERTIME', 'Lembur', PayrollItemLine::CATEGORY_EARNING, true, $overtime['amount']);
        }

        if (PayrollAmounts::isPositive($unpaidDeduction)) {
            $lines[] = $this->line(null, 'UNPAID_LEAVE', 'Potongan Cuti Tanpa Gaji/Absen', PayrollItemLine::CATEGORY_DEDUCTION, true, $unpaidDeduction);
        }

        $gross = PayrollAmounts::maxZero(PayrollAmounts::sub(
            PayrollAmounts::add(
                $amounts['base_salary'],
                $amounts['taxable_allowances'],
                $amounts['non_taxable_allowances'],
                $overtime['amount'],
                $amounts['thr_bonus_amount'],
            ),
            $unpaidDeduction,
        ));

        $item = [
            'base_salary' => $amounts['base_salary'],
            'taxable_allowances' => $amounts['taxable_allowances'],
            'non_taxable_allowances' => $amounts['non_taxable_allowances'],
            'overtime_amount' => $overtime['amount'],
            'thr_bonus_amount' => $amounts['thr_bonus_amount'],
            'gross_income' => $gross,
            'gross_up_allowance' => '0.00',
            'other_deductions' => $amounts['other_deductions'],
        ];

        $item = array_merge($item, $isRegular
            ? $this->bpjsFields($profile, $amounts, $asOf, $lines)
            : $this->emptyBpjsFields());

        $tax = $this->tax($run, $employment, $profile, $item, $start, $asOf);
        $item['pph21_amount'] = PayrollAmounts::money($tax['pph21']);
        $item['gross_up_allowance'] = PayrollAmounts::money($tax['allowance']);
        // Tunjangan gross-up (PPh ditanggung perusahaan) adalah bagian dari penghasilan bruto item.
        $item['gross_income'] = PayrollAmounts::add($gross, $item['gross_up_allowance']);

        if (PayrollAmounts::isPositive($item['gross_up_allowance'])) {
            $lines[] = $this->line(null, 'GROSS_UP_ALLOWANCE', 'Tunjangan PPh 21 (Gross Up)', PayrollItemLine::CATEGORY_ALLOWANCE, true, $item['gross_up_allowance']);
        }

        $item['net_pay'] = PayrollAmounts::sub(
            PayrollAmounts::sub(
                PayrollAmounts::sub(
                    $item['gross_income'],
                    PayrollAmounts::add($item['bpjs_jkn_employee'], $item['bpjs_jht_employee'], $item['bpjs_jp_employee']),
                ),
                $item['pph21_amount'],
            ),
            $item['other_deductions'],
        );

        $lines[] = $this->line(null, 'PPH21', 'PPh 21', PayrollItemLine::CATEGORY_TAX, false, $item['pph21_amount']);

        return [
            'attributes' => array_merge($item, $this->snapshot($profile, $tax['ter_category']), [
                'unpaid_leave_days' => $unpaidDays,
                'overtime_hours' => $overtime['hours'],
            ]),
            'lines' => $lines,
            'sources' => $sources,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array{
     *     base_salary: string, taxable_allowances: string, non_taxable_allowances: string,
     *     thr_bonus_amount: string, other_deductions: string, overtime_wage: string,
     *     bpjs_kes_wage: string, bpjs_tk_wage: string
     * }
     */
    private function aggregateComponents(PayrollRun $run, Employment $employment, CarbonImmutable $start, CarbonImmutable $end, array &$lines): array
    {
        $totals = [
            'base_salary' => '0.00',
            'taxable_allowances' => '0.00',
            'non_taxable_allowances' => '0.00',
            'thr_bonus_amount' => '0.00',
            'other_deductions' => '0.00',
            'overtime_wage' => '0.00',
            'bpjs_kes_wage' => '0.00',
            'bpjs_tk_wage' => '0.00',
        ];

        $thrMonths = $run->run_type === PayrollRun::TYPE_THR && $run->holiday_date !== null
            ? $this->thr->serviceMonths($employment, $run->holiday_date)
            : null;

        foreach ($this->activeComponents((int) $employment->employee_id, $start, $end) as $row) {
            $component = $row->payrollComponent;

            if ($component === null || ! $component->is_active || ! $this->includedInRun($run->run_type, $component->code, $component->calculation_type)) {
                continue;
            }

            $amount = PayrollAmounts::money((string) $row->amount);
            $lineName = $component->name;

            if ($thrMonths !== null) {
                $amount = $this->thr->amount($amount, $thrMonths);
                $lineName = sprintf('%s (masa kerja %d/%d bulan)', mb_substr($lineName, 0, 90), $thrMonths, ThrEntitlement::FULL_SERVICE_MONTHS);
            }

            $isRegular = $run->run_type === PayrollRun::TYPE_REGULAR;

            if ($component->type === 'deduction') {
                $totals['other_deductions'] = PayrollAmounts::add($totals['other_deductions'], $amount);
                $lines[] = $this->line($component->id, $component->code, $component->name, PayrollItemLine::CATEGORY_DEDUCTION, false, $amount);

                continue;
            }

            $category = PayrollItemLine::CATEGORY_ALLOWANCE;

            if ($component->code === self::BASIC_SALARY_CODE) {
                $totals['base_salary'] = PayrollAmounts::add($totals['base_salary'], $amount);
                $category = PayrollItemLine::CATEGORY_EARNING;
            } elseif (in_array($component->code, [self::THR_CODE, self::BONUS_CODE], true) && $component->is_taxable) {
                $totals['thr_bonus_amount'] = PayrollAmounts::add($totals['thr_bonus_amount'], $amount);
                $category = PayrollItemLine::CATEGORY_EARNING;
            } elseif ($component->is_taxable) {
                $totals['taxable_allowances'] = PayrollAmounts::add($totals['taxable_allowances'], $amount);
            } else {
                $totals['non_taxable_allowances'] = PayrollAmounts::add($totals['non_taxable_allowances'], $amount);
            }

            $lines[] = $this->line($component->id, $component->code, $lineName, $category, (bool) $component->is_taxable, $amount);

            if (! $isRegular) {
                continue;
            }

            if ($component->code === self::BASIC_SALARY_CODE || $component->is_fixed_allowance) {
                $totals['overtime_wage'] = PayrollAmounts::add($totals['overtime_wage'], $amount);
            }

            if ($component->is_bpjs_kesehatan_base) {
                $totals['bpjs_kes_wage'] = PayrollAmounts::add($totals['bpjs_kes_wage'], $amount);
            }

            if ($component->is_bpjs_ketenagakerjaan_base) {
                $totals['bpjs_tk_wage'] = PayrollAmounts::add($totals['bpjs_tk_wage'], $amount);
            }
        }

        return $totals;
    }

    /**
     * @return Collection<int, EmployeeSalaryComponent>
     */
    private function activeComponents(int $employeeId, CarbonImmutable $start, CarbonImmutable $end): Collection
    {
        return EmployeeSalaryComponent::query()
            ->with('payrollComponent')
            ->where('employee_id', $employeeId)
            ->where('is_active', true)
            ->whereDate('effective_from', '<=', $end->toDateString())
            ->where(function ($query) use ($start): void {
                $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $start->toDateString());
            })
            ->orderBy('payroll_component_id')
            ->orderBy('id')
            ->get();
    }

    private function includedInRun(string $runType, string $code, string $calculationType): bool
    {
        $special = in_array($code, [self::THR_CODE, self::BONUS_CODE], true);

        return match ($runType) {
            PayrollRun::TYPE_THR => $code === self::THR_CODE,
            PayrollRun::TYPE_BONUS => $code === self::BONUS_CODE,
            PayrollRun::TYPE_OFF_CYCLE => ! $special && $calculationType === 'manual',
            default => ! $special && $calculationType !== 'overtime',
        };
    }

    /**
     * Lembur disetujui pada periode yang belum terkunci. Upah per jam = upah tetap / pembagi per pengajuan.
     *
     * Baris dikunci (`lockForUpdate`) dan ID-nya dikembalikan lewat `$consumedIds`.
     *
     * @param  list<int>  $consumedIds
     * @return array{amount: string, hours: string}
     */
    private function overtime(PayrollRun $run, int $employeeId, CarbonImmutable $start, CarbonImmutable $end, string $monthlyWage, array &$consumedIds): array
    {
        $amount = '0';
        $minutes = 0;

        $requests = OvertimeRequest::query()
            ->where('branch_id', $run->branch_id)
            ->where('employee_id', $employeeId)
            ->where('status', OvertimeRequest::STATUS_APPROVED)
            ->where('is_locked_by_payroll', false)
            ->whereBetween('overtime_date', [$start->toDateString(), $end->toDateString()])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($requests as $request) {
            $consumedIds[] = (int) $request->getKey();
            $divisor = (string) max(1, (int) $request->hourly_divisor_snapshot);
            $perRequest = bcdiv(bcmul((string) $request->multiplier_hours, $monthlyWage, 6), $divisor, 6);
            $amount = bcadd($amount, $perRequest, 6);
            $minutes += (int) $request->duration_minutes;
        }

        return [
            'amount' => bcadd($amount, '0', PayrollAmounts::SCALE),
            'hours' => bcdiv((string) $minutes, '60', PayrollAmounts::SCALE),
        ];
    }

    /**
     * Cuti berstatus approved dengan jenis tidak berbayar (proporsional atas hari yang beririsan dengan
     * periode) ditambah hari absen pada catatan absensi. Semua query dibatasi cabang run; baris cuti dan
     * absensi dikunci dan ID-nya dicatat di `$sources`.
     *
     * @param  array{attendance: list<int>, overtime: list<int>, leave: list<int>}  $sources
     */
    private function unpaidLeaveDays(PayrollRun $run, int $employeeId, CarbonImmutable $start, CarbonImmutable $end, array &$sources): string
    {
        $days = '0';
        $periodStart = $start->startOfDay();
        $periodEnd = $end->startOfDay();

        $leaves = LeaveRequest::query()
            ->where('branch_id', $run->branch_id)
            ->where('employee_id', $employeeId)
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->whereHas('leaveType', fn ($query) => $query->where('is_paid', false))
            ->whereDate('start_date', '<=', $periodEnd->toDateString())
            ->whereDate('end_date', '>=', $periodStart->toDateString())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($leaves as $leave) {
            $leaveStart = CarbonImmutable::parse($leave->start_date)->startOfDay();
            $leaveEnd = CarbonImmutable::parse($leave->end_date)->startOfDay();
            $from = $leaveStart->greaterThan($periodStart) ? $leaveStart : $periodStart;
            $to = $leaveEnd->lessThan($periodEnd) ? $leaveEnd : $periodEnd;
            $span = $this->inclusiveDays($leaveStart, $leaveEnd);
            $overlap = $this->inclusiveDays($from, $to);

            $days = bcadd($days, bcdiv(bcmul((string) $leave->total_days, (string) $overlap, 6), (string) $span, 6), 6);
            $sources['leave'][] = (int) $leave->getKey();
        }

        $absent = 0;

        $attendance = AttendanceRecord::query()
            ->where('branch_id', $run->branch_id)
            ->where('employee_id', $employeeId)
            ->whereBetween('attendance_date', [$periodStart->toDateString(), $periodEnd->toDateString()])
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'status']);

        foreach ($attendance as $record) {
            $sources['attendance'][] = (int) $record->getKey();

            if ($record->status === AttendanceRecord::STATUS_ABSENT) {
                $absent++;
            }
        }

        return bcadd(bcadd($days, (string) $absent, 6), '0', PayrollAmounts::SCALE);
    }

    /**
     * Jumlah hari kalender inklusif antara dua tanggal (dinormalisasi startOfDay, selisih integer).
     */
    private function inclusiveDays(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return (int) $from->startOfDay()->toDateTimeImmutable()->diff($to->startOfDay()->toDateTimeImmutable())->days + 1;
    }

    /**
     * @param  array<string, string>  $amounts
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, string>
     */
    private function bpjsFields(EmployeeHrProfile $profile, array $amounts, string $asOf, array &$lines): array
    {
        $fields = $this->emptyBpjsFields();
        $programs = [];

        if ($profile->is_bpjs_kesehatan_enrolled) {
            $result = $this->bpjs->calculate(
                $amounts['bpjs_kes_wage'],
                $asOf,
                ['jht' => false, 'jp' => false, 'jkm' => false, 'jkk' => false],
            );
            $programs = [...$programs, ...$result['programs']];
        }

        if ($profile->is_bpjs_ketenagakerjaan_enrolled) {
            $result = $this->bpjs->calculate(
                $amounts['bpjs_tk_wage'],
                $asOf,
                ['jkn' => false],
                'jkk_' . $profile->jkk_risk_group,
            );
            $programs = [...$programs, ...$result['programs']];
        }

        foreach ($programs as $program) {
            $key = str_starts_with((string) $program['program'], 'jkk_') ? 'jkk' : (string) $program['program'];
            $employer = PayrollAmounts::money((string) $program['employer_amount']);
            $employee = PayrollAmounts::money((string) $program['employee_amount']);

            $fields['bpjs_' . $key . '_employer'] = $employer;
            $lines[] = $this->line(null, 'BPJS_' . strtoupper($key) . '_ER', (string) $program['name'] . ' (Pemberi Kerja)', PayrollItemLine::CATEGORY_BPJS_EMPLOYER, (bool) $program['employer_is_taxable_object'], $employer);

            if (array_key_exists('bpjs_' . $key . '_employee', $fields)) {
                $fields['bpjs_' . $key . '_employee'] = $employee;
                $lines[] = $this->line(null, 'BPJS_' . strtoupper($key) . '_EE', (string) $program['name'] . ' (Karyawan)', PayrollItemLine::CATEGORY_BPJS_EMPLOYEE, false, $employee);
            }
        }

        return $fields;
    }

    /**
     * @return array<string, string>
     */
    private function emptyBpjsFields(): array
    {
        return array_fill_keys([
            'bpjs_jkk_employer',
            'bpjs_jkm_employer',
            'bpjs_jkn_employer',
            'bpjs_jht_employer',
            'bpjs_jp_employer',
            'bpjs_jkn_employee',
            'bpjs_jht_employee',
            'bpjs_jp_employee',
        ], '0.00');
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{pph21: string, allowance: string, ter_category: string|null}
     */
    private function tax(PayrollRun $run, Employment $employment, EmployeeHrProfile $profile, array $item, CarbonImmutable $start, string $asOf): array
    {
        $ptkp = (string) $profile->ptkp_status;
        $method = (string) $profile->tax_calculation_method;
        $taxable = PayrollAmounts::taxableGross($item);
        $terCategory = $this->terCategory($ptkp, $asOf);
        $employeeId = (int) $employment->employee_id;

        if ($this->needsTrueUp($run, $employment)) {
            $ytd = $this->ytd($run, $employeeId);
            $december = $this->pph21->calculateDecemberAnnualization(
                ytdTaxableGross: PayrollAmounts::add($ytd['gross'], $taxable),
                ytdEmployeeJhtJp: PayrollAmounts::add($ytd['jht_jp'], PayrollAmounts::employeeJhtJp($item)),
                ytdPph21Paid: PayrollAmounts::maxZero($ytd['pph21']),
                monthsWorked: $this->monthsWorked($run, $employment),
                ptkpCode: $ptkp,
                asOfDate: $asOf,
                method: $method,
            );

            return [
                'pph21' => (string) $december['december_pph21'],
                'allowance' => (string) $december['tax_allowance'],
                'ter_category' => $terCategory,
            ];
        }

        $prior = $this->priorSameMonthTaxableGross($run, $employeeId);

        if (! PayrollAmounts::isPositive($prior)) {
            $monthly = $this->pph21->calculateMonthlyTer($taxable, $ptkp, $asOf, $method);

            return [
                'pph21' => (string) $monthly['pph21'],
                'allowance' => (string) $monthly['tax_allowance'],
                'ter_category' => (string) $monthly['ter_category'],
            ];
        }

        // Jan-Nov, semua jenis run: TER inkremental atas akumulasi run bulan yang sama
        // (TER(prior + ini) - TER(prior)) sehingga urutan run (THR sebelum reguler) tidak mengurangi potongan.
        $combined = $this->pph21->calculateMonthlyTer(PayrollAmounts::add($prior, $taxable), $ptkp, $asOf, $method);
        $base = $this->pph21->calculateMonthlyTer($prior, $ptkp, $asOf, $method);

        return [
            'pph21' => bcsub((string) $combined['pph21'], (string) $base['pph21'], 0),
            'allowance' => bcsub((string) $combined['tax_allowance'], (string) $base['tax_allowance'], 0),
            'ter_category' => $terCategory,
        ];
    }

    /**
     * True-up Pasal 17 pada Desember atau bila masa kerja berakhir (terminasi) pada periode run.
     */
    private function needsTrueUp(PayrollRun $run, Employment $employment): bool
    {
        if ($run->period_month === 12) {
            return true;
        }

        $termination = $employment->termination_date;

        return $termination !== null
            && (int) $termination->year === $run->period_year
            && (int) $termination->month === $run->period_month;
    }

    private function monthsWorked(PayrollRun $run, Employment $employment): int
    {
        // Tanggal masuk paling awal karyawan: perpanjangan kontrak/mutasi (penempatan baru) tidak
        // mereset masa kerja tahun berjalan.
        $earliest = Employment::query()
            ->where('employee_id', $employment->employee_id)
            ->where(fn ($query) => $query->whereNull('termination_date')
                ->orWhereDate('termination_date', '>=', sprintf('%04d-01-01', $run->period_year)))
            ->min('hire_date');
        $hire = $earliest !== null ? CarbonImmutable::parse((string) $earliest) : $employment->hire_date;
        $firstMonth = (int) $hire->year === $run->period_year ? (int) $hire->month : 1;

        return max(1, min(12, $run->period_month - $firstMonth + 1));
    }

    /**
     * Akumulasi penghasilan kena pajak, iuran JHT+JP karyawan, dan PPh 21 dari run lain pada tahun yang sama
     * (sampai bulan run ini) milik karyawan yang sama.
     *
     * @return array{gross: string, jht_jp: string, pph21: string}
     */
    private function ytd(PayrollRun $run, int $employeeId): array
    {
        $gross = '0.00';
        $jhtJp = '0.00';
        $pph21 = '0.00';

        $items = PayrollItem::query()
            ->where('employee_id', $employeeId)
            ->whereHas('run', function ($query) use ($run): void {
                $query->where('period_year', $run->period_year)
                    ->where('period_month', '<=', $run->period_month)
                    ->whereKeyNot($run->getKey())
                    ->whereIn('status', PayrollRun::COUNTED_STATUSES);
            })
            ->get();

        foreach ($items as $previous) {
            $row = $previous->getAttributes();
            $gross = PayrollAmounts::add($gross, PayrollAmounts::taxableGross($row, true));
            $jhtJp = PayrollAmounts::add($jhtJp, PayrollAmounts::employeeJhtJp($row));
            $pph21 = PayrollAmounts::add($pph21, (string) $row['pph21_amount']);
        }

        return ['gross' => $gross, 'jht_jp' => $jhtJp, 'pph21' => $pph21];
    }

    /**
     * Total penghasilan kena pajak (tanpa gross-up) dari SEMUA run terhitung lain pada bulan dan tahun
     * yang sama milik karyawan ini, apa pun jenis run-nya.
     */
    private function priorSameMonthTaxableGross(PayrollRun $run, int $employeeId): string
    {
        $total = '0.00';

        $items = PayrollItem::query()
            ->where('employee_id', $employeeId)
            ->whereHas('run', function ($query) use ($run): void {
                $query->where('period_year', $run->period_year)
                    ->where('period_month', $run->period_month)
                    ->whereKeyNot($run->getKey())
                    ->whereIn('status', PayrollRun::COUNTED_STATUSES);
            })
            ->get();

        foreach ($items as $previous) {
            $total = PayrollAmounts::add($total, PayrollAmounts::taxableGross($previous->getAttributes()));
        }

        return $total;
    }

    private function terCategory(string $ptkp, string $asOf): ?string
    {
        $category = Pph21PtkpConfig::query()
            ->where('ptkp_code', $ptkp)
            ->effectiveOn($asOf)
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->value('ter_category');

        return is_string($category) ? $category : null;
    }

    /**
     * Snapshot identitas pajak dan bank (masked) untuk retensi 10 tahun UU KUP.
     *
     * @return array<string, mixed>
     */
    private function snapshot(EmployeeHrProfile $profile, ?string $terCategory): array
    {
        return [
            'ptkp_status' => (string) $profile->ptkp_status,
            'ter_category' => $terCategory,
            'tax_calculation_method' => (string) $profile->tax_calculation_method,
            'npwp_masked' => PiiMasker::mask($profile->npwp_16_last4),
            'nik_masked' => PiiMasker::mask($profile->nik_last4),
            'bank_name' => $profile->bank_name,
            'bank_account_holder' => $profile->bank_account_holder,
            'bank_account_last4' => $profile->bank_account_number_last4,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function line(?int $componentId, string $code, string $name, string $category, bool $taxable, string $amount): array
    {
        return [
            'payroll_component_id' => $componentId,
            'code' => $code,
            'name' => $name,
            'category' => $category,
            'is_taxable' => $taxable,
            'amount' => $amount,
        ];
    }
}

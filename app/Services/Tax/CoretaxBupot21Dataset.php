<?php

namespace App\Services\Tax;

use App\Models\Branch;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\PayrollItem;
use App\Models\PayrollItemLine;
use App\Models\PayrollRun;
use App\Services\Hr\PayrollAmounts;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Baris ekspor Coretax Bukti Potong PPh 21 karyawan dari `payroll_items` (T3A-PR6, #1064).
 *
 * Satu baris per karyawan: bulanan = akumulasi item satu masa pajak pada cabang batch; 1721-A1 = akumulasi
 * item setahun karyawan yang masa pajak terakhirnya adalah masa pajak batch. Hanya item dari run
 * `approved|posted|paid`.
 *
 * NIK/NPWP didekripsi lewat cast `SafeEncryptedString` HANYA di sini, dan hanya dipanggil setelah
 * gerbang izin `hr_payroll.export_coretax` + `hr_payroll.view_sensitive` lolos (lihat
 * {@see CoretaxPayrollAccessGate}). Nilai identitas tidak pernah ditulis ke log.
 *
 * Seluruh aritmetika BCMath (tanpa `(float)`). PPh 21 bersih negatif (lebih bayar Desember/terminasi)
 * dikeluarkan sebagai `pph21_overpaid` positif dengan `pph21_withheld` = 0.
 */
class CoretaxBupot21Dataset
{
    public const STATUS_WITHHELD = 'dipotong';

    public const STATUS_NIL = 'nihil';

    public const STATUS_OVERPAID = 'lebih_bayar';

    private const LAST_TAX_PERIOD_MONTH = 12;

    /**
     * Status kepegawaian peserta magang di data karyawan. `employment_type` tidak dipakai karena hanya terisi
     * dari rekrutmen dan tidak dapat diubah setelah peserta magang diangkat.
     */
    private const EMPLOYMENT_STATUS_INTERN = 'intern';

    /** Komponen gaji berupa natura atau kenikmatan (`payroll_components.type`). */
    private const COMPONENT_BENEFIT_IN_KIND = 'benefit_in_kind';

    /** Jumlah natura kena pajak per item, dihitung basis data agar rincian slip tidak perlu dimuat. */
    private const BENEFIT_IN_KIND_SUM = 'benefit_in_kind_total';

    public function isBupot21(CoretaxExportBatch $batch): bool
    {
        return in_array($batch->export_type, CoretaxExportTemplate::BUPOT21_TYPES, true);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(CoretaxExportBatch $batch): Collection
    {
        $items = $this->itemsQuery($batch)
            ->with(['employee.hrProfile', 'employee.employments.position', 'run:id,document_number,period_year,period_month'])
            ->when($this->isAnnual($batch), fn (Builder $query): Builder => $query->withSum([
                'lines as ' . self::BENEFIT_IN_KIND_SUM => fn (Builder $line): Builder => $line
                    ->where('category', PayrollItemLine::CATEGORY_ALLOWANCE)
                    ->where('is_taxable', true)
                    ->whereRelation('payrollComponent', 'type', self::COMPONENT_BENEFIT_IN_KIND),
            ], 'amount'))
            ->orderBy('employee_id')
            ->orderBy('id')
            ->get();

        $rows = $items
            ->groupBy('employee_id')
            ->map(fn (Collection $group): array => $this->buildRow($group, $batch))
            ->values();

        // Desember atau bulan pegawai tetap berhenti adalah masa pajak terakhirnya: dilaporkan lewat 1721-A1, dan
        // Coretax menolak BPMP dan 1721-A1 pada masa yang sama. Rekap CSV tetap memuat semua karyawan.
        return match ($batch->export_type) {
            CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML => $rows
                ->reject(fn (array $row): bool => $row['is_permanent_employee'] && $row['leaves_in_period'])
                ->values(),
            CoretaxExportTemplate::TYPE_BUPOT21_A1_XML => $rows
                ->filter(fn (array $row): bool => $row['period_month'] === self::LAST_TAX_PERIOD_MONTH || $row['leaves_in_period'])
                ->values(),
            default => $rows,
        };
    }

    /**
     * Produksi: kunci item kandidat, baca ulang baris, lalu klaim atomik item yang belum diklaim batch lain.
     * Simulasi dan 1721-A1 (rekap setahun, hanya membaca) tidak mengklaim apa pun, sehingga ekspor bulanan
     * produksi untuk masa yang sama tetap bisa dijalankan.
     *
     * @param  callable(Collection<int, array<string, mixed>>): void  $assertGate
     * @return Collection<int, array<string, mixed>>
     */
    public function claim(CoretaxExportBatch $batch, callable $assertGate): Collection
    {
        return DB::transaction(function () use ($batch, $assertGate): Collection {
            if ($this->claimsItems($batch)) {
                $this->itemsQuery($batch)->select('payroll_items.id')->lockForUpdate()->pluck('payroll_items.id');
            }

            $rows = $this->rows($batch);
            $assertGate($rows);

            if ($this->claimsItems($batch) && $rows->isNotEmpty()) {
                PayrollItem::query()
                    ->whereIn('id', $this->itemIds($rows))
                    ->whereNull('coretax_export_batch_id')
                    ->update(['coretax_export_batch_id' => $batch->id]);
            }

            return $rows;
        });
    }

    /**
     * Tandai item yang diklaim batch ini sebagai exported (hanya produksi).
     */
    public function markExported(CoretaxExportBatch $batch): void
    {
        if (! $this->claimsItems($batch)) {
            return;
        }

        PayrollItem::query()
            ->where('coretax_export_batch_id', $batch->id)
            ->update(['coretax_export_status' => PayrollItem::CORETAX_EXPORTED]);
    }

    /**
     * Lepas klaim item batch ini yang belum exported (dipanggil saat job gagal).
     */
    public function releaseClaims(CoretaxExportBatch $batch): void
    {
        if (! $this->claimsItems($batch)) {
            return;
        }

        PayrollItem::query()
            ->where('coretax_export_batch_id', $batch->id)
            ->where('coretax_export_status', '!=', PayrollItem::CORETAX_EXPORTED)
            ->update(['coretax_export_batch_id' => null]);
    }

    /**
     * Total DPP (penghasilan kena pajak) dan pajak (PPh 21 dipotong) baris batch.
     *
     * @param  Collection<int, covariant Model|array<string, mixed>>  $rows
     * @return array{dpp: string, tax: string}
     */
    public function totals(Collection $rows): array
    {
        $dpp = '0.00';
        $tax = '0.00';

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $dpp = PayrollAmounts::add($dpp, (string) $row['taxable_gross']);
            $tax = PayrollAmounts::add($tax, (string) $row['pph21_withheld']);
        }

        return ['dpp' => $dpp, 'tax' => $tax];
    }

    private function claimsItems(CoretaxExportBatch $batch): bool
    {
        // 1721-A1 hanya membaca item setahun: tidak boleh mengklaimnya, kalau tidak ekspor bulanan produksi
        // yang belum dibuat terkunci selamanya.
        return ! $batch->is_simulation && ! $this->isAnnual($batch);
    }

    private function isAnnual(CoretaxExportBatch $batch): bool
    {
        return $batch->export_type === CoretaxExportTemplate::TYPE_BUPOT21_A1_XML;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<int>
     */
    private function itemIds(Collection $rows): array
    {
        return $rows->pluck('payroll_item_ids')->flatten()->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * Bulanan: hanya item yang belum diklaim batch produksi lain (simulasi boleh mengulang).
     *
     * @return Builder<PayrollItem>
     */
    private function itemsQuery(CoretaxExportBatch $batch): Builder
    {
        $periodItems = PayrollItem::query()->whereHas('run', function (Builder $run) use ($batch): void {
            $run->where('branch_id', $batch->branch_id)
                ->whereIn('status', PayrollRun::PAYABLE_STATUSES)
                ->where('period_year', $batch->tax_period_year)
                ->where('period_month', $batch->tax_period_month);
        });

        if ($this->isAnnual($batch)) {
            return $this->annualItemsQuery($batch, $periodItems);
        }

        return $periodItems->when(! $batch->is_simulation, fn (Builder $query): Builder => $query->whereNull('coretax_export_batch_id'));
    }

    /**
     * 1721-A1: seluruh item tahun itu milik karyawan yang digaji cabang batch pada masa pajak batch, termasuk
     * yang sudah diklaim ekspor bulanan. Item dari cabang lain ikut bila NPWP pemotongnya sama, karena bukti
     * potongnya satu per pemotong walau karyawan pindah cabang di tengah tahun.
     *
     * @param  Builder<PayrollItem>  $periodItems
     * @return Builder<PayrollItem>
     */
    private function annualItemsQuery(CoretaxExportBatch $batch, Builder $periodItems): Builder
    {
        $npwp = Branch::query()->whereKey($batch->branch_id)->value('npwp_16');
        $branchIds = blank($npwp)
            ? [$batch->branch_id]
            : Branch::query()->where('npwp_16', $npwp)->pluck('id')->all();

        return PayrollItem::query()
            ->whereIn('employee_id', $periodItems->select('employee_id'))
            ->whereHas('run', function (Builder $run) use ($batch, $branchIds): void {
                $run->whereIn('branch_id', $branchIds)
                    ->whereIn('status', PayrollRun::PAYABLE_STATUSES)
                    ->where('period_year', $batch->tax_period_year)
                    ->where('period_month', '<=', $batch->tax_period_month);
            });
    }

    /**
     * @param  Collection<int, PayrollItem>  $group  item satu karyawan
     * @return array<string, mixed>
     */
    private function buildRow(Collection $group, CoretaxExportBatch $batch): array
    {
        // Item terbaru menurut masa pajak (bukan id) agar run susulan bulan lama tidak menimpa snapshot Desember.
        $latest = $group
            ->sortBy(fn (PayrollItem $item): array => [(int) $item->run?->period_month, (int) $item->id])
            ->last();
        $employee = $latest->employee;
        $profile = $employee->hrProfile;

        $gross = '0.00';
        $taxable = '0.00';
        $allowance = '0.00';
        $jhtJp = '0.00';
        $pph21 = '0.00';

        foreach ($group as $item) {
            $attributes = $item->attributesToArray();
            $gross = PayrollAmounts::add($gross, (string) $item->gross_income);
            $taxable = PayrollAmounts::add($taxable, PayrollAmounts::taxableGross($attributes, includeGrossUp: true));
            $allowance = PayrollAmounts::add($allowance, (string) $item->gross_up_allowance);
            $jhtJp = PayrollAmounts::add($jhtJp, PayrollAmounts::employeeJhtJp($attributes));
            $pph21 = PayrollAmounts::add($pph21, (string) $item->pph21_amount);
        }

        $months = $group->map(fn (PayrollItem $item): int => (int) $item->run?->period_month);
        $period = CarbonImmutable::createStrict($batch->tax_period_year, $batch->tax_period_month, 1);
        $employment = $this->employmentInPeriod($employee, $batch->branch_id, $period);
        $comparison = bccomp($pph21, '0', PayrollAmounts::SCALE);

        return [
            'branch_id' => $batch->branch_id,
            'employee_code' => (string) $employee->employee_id,
            'name' => (string) $employee->name,
            'nik' => (string) $profile?->nik_encrypted,
            'npwp' => (string) $profile?->npwp_16_encrypted,
            'ptkp_status' => (string) $latest->ptkp_status,
            'ter_category' => (string) ($latest->ter_category ?? ''),
            'tax_calculation_method' => (string) $latest->tax_calculation_method,
            'period_month' => $batch->tax_period_month,
            'period_year' => $batch->tax_period_year,
            'period_start_month' => (int) $months->min(),
            'period_end_month' => (int) $months->max(),
            'gross_income' => $gross,
            'taxable_gross' => $taxable,
            'tax_allowance' => $allowance,
            'employee_jht_jp' => $jhtJp,
            'pph21_withheld' => PayrollAmounts::maxZero($pph21),
            'pph21_overpaid' => $comparison === -1 ? ltrim($pph21, '-') : '0.00',
            'pph21_status' => match ($comparison) {
                1 => self::STATUS_WITHHELD,
                -1 => self::STATUS_OVERPAID,
                default => self::STATUS_NIL,
            },
            'position' => Str::squish((string) $employment?->position?->name),
            'is_permanent_employee' => $employment?->employment_status !== self::EMPLOYMENT_STATUS_INTERN,
            'leaves_in_period' => $employment?->termination_date?->isSameMonth($period) ?? false,
            'payroll_run_numbers' => $group->pluck('run.document_number')->unique()->values()->all(),
            'payroll_item_ids' => $group->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            ...($this->isAnnual($batch) ? [
                ...$this->incomeGroups($group, $taxable, $allowance),
                ...$this->workedMonths($employee, $batch, $months),
            ] : []),
        ];
    }

    /**
     * Penghasilan kena pajak menurut kelompok formulir 1721-A1. Gaji adalah sisanya (gaji pokok dikurangi
     * potongan cuti tanpa gaji), sehingga jumlah semua kelompok selalu sama dengan `$taxable`.
     *
     * @param  Collection<int, PayrollItem>  $group
     * @return array<string, string>
     */
    private function incomeGroups(Collection $group, string $taxable, string $taxAllowance): array
    {
        $sum = fn (string ...$columns): string => PayrollAmounts::add(...$group->flatMap(
            fn (PayrollItem $item): array => array_map(fn (string $column): string => (string) ($item->getAttribute($column) ?? '0'), $columns),
        ));

        $benefitInKind = $sum(self::BENEFIT_IN_KIND_SUM);
        $groups = [
            'other_benefit' => PayrollAmounts::sub($sum('taxable_allowances', 'overtime_amount'), $benefitInKind),
            'employer_insurance' => $sum('bpjs_jkk_employer', 'bpjs_jkm_employer', 'bpjs_jkn_employer'),
            'benefit_in_kind' => $benefitInKind,
            'thr_bonus' => $sum('thr_bonus_amount'),
        ];

        return ['salary' => PayrollAmounts::sub($taxable, PayrollAmounts::add($taxAllowance, ...array_values($groups))), ...$groups];
    }

    /**
     * Bulan pertama bekerja pada tahun pajak itu, dengan aturan yang sama seperti biaya jabatan di payroll
     * (tanggal masuk paling awal), dan bulan yang payroll-nya tidak ada. Bulan masuk boleh kosong karena
     * karyawan yang masuk setelah payroll bulan itu dihitung baru digaji bulan berikutnya. Bulan bergaji sebelum
     * tanggal masuk (dipekerjakan kembali dengan mengubah tanggal masuk) tetap dihitung, sehingga jedanya terlihat.
     *
     * @param  Collection<int, int>  $paidMonths
     * @return array{first_month: int, missing_months: list<int>}
     */
    private function workedMonths(Employee $employee, CoretaxExportBatch $batch, Collection $paidMonths): array
    {
        $year = $batch->tax_period_year;
        $hireDate = $employee->employments
            ->filter(fn (Employment $employment): bool => $employment->termination_date === null || $employment->termination_date->year >= $year)
            ->min('hire_date');
        $hiredThisYear = $hireDate?->year === $year;
        $firstMonth = min($hiredThisYear ? $hireDate->month : 1, $paidMonths->min());

        return [
            'first_month' => $firstMonth,
            'missing_months' => collect(range($firstMonth, $batch->tax_period_month))
                ->reject(fn (int $month): bool => $hiredThisYear && $month === $firstMonth)
                ->diff($paidMonths)
                ->values()
                ->all(),
        ];
    }

    /**
     * Penempatan pada masa pajak, dengan urutan yang sama seperti perhitungan payroll: penempatan aktif lebih
     * dulu, lalu yang terbaru. Penempatan cabang lain dipakai bila karyawan sudah dipindahkan, karena mutasi
     * lewat formulir karyawan mengubah penempatan yang sama.
     */
    private function employmentInPeriod(Employee $employee, int $branchId, CarbonImmutable $period): ?Employment
    {
        return $employee->employments
            ->filter(fn (Employment $employment): bool => $employment->hire_date->lte($period->endOfMonth())
                && ($employment->termination_date === null || $employment->termination_date->gte($period)))
            ->sortByDesc(fn (Employment $employment): array => [
                $employment->branch_id === $branchId,
                $employment->is_current,
                $employment->id,
            ])
            ->first();
    }
}

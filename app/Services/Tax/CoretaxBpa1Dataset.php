<?php

namespace App\Services\Tax;

use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Services\Hr\Pph21TerCalculator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Baris ekspor 1721-A1 pegawai tetap untuk templat resmi DJP BPA1 (#1948).
 *
 * Satu baris per karyawan pada masa pajak terakhirnya, dari baris {@see CoretaxBupot21Dataset}. Data wajib
 * yang kosong menghentikan ekspor dengan pesan yang menyebut cabang, tahun, dan karyawannya.
 */
class CoretaxBpa1Dataset extends CoretaxEmployeeSlipDataset
{
    private const STATUS_FULL_YEAR = 'FullYear';

    private const STATUS_PARTIAL_YEAR = 'PartialYear';

    /** Petunjuk BPA1 hanya mengenal TK, K, dan HB (Lampiran huruf A PER-11/PJ/2025, huruf A.5). */
    private const TAX_EXEMPTION_STATUS = '/\A(TK|K|HB)\/[0-3]\z/';

    public function __construct(private readonly Pph21TerCalculator $pph21) {}

    /**
     * @param  Collection<int, covariant Model|array<string, mixed>>  $records  baris {@see CoretaxBupot21Dataset::rows()}
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(Collection $records): Collection
    {
        /** @var Collection<int, array<string, mixed>> $employees */
        $employees = $records->values()->toBase();

        if ($employees->isEmpty()) {
            return $employees;
        }

        $branch = Branch::query()->findOrFail($employees[0]['branch_id']);
        $this->assertReportable($branch, $employees);

        return $employees->map(fn (array $employee): array => $this->row($branch, $employee));
    }

    protected function errorCode(): string
    {
        return 'coretax_export.bpa1_incomplete';
    }

    /**
     * @param  array<string, mixed>  $employee
     * @return array<string, mixed>
     */
    private function row(Branch $branch, array $employee): array
    {
        $isFullYear = $employee['first_month'] === 1 && $employee['period_month'] === 12;

        return [
            'tax_period_month_start' => $employee['first_month'],
            'tax_period_month_end' => $employee['period_month'],
            'tax_period_year' => $employee['period_year'],
            'counterpart_tin' => $this->tin($employee),
            'tax_exemption_status' => $employee['ptkp_status'],
            'withholding_status' => $isFullYear ? self::STATUS_FULL_YEAR : self::STATUS_PARTIAL_YEAR,
            'position' => $employee['position'],
            'salary' => $this->withoutTrailingZeros($employee['salary']),
            'gross_up' => $this->isGrossedUp($employee) ? 'Yes' : 'No',
            'income_tax_benefit' => $this->withoutTrailingZeros($employee['tax_allowance']),
            'other_benefit' => $this->withoutTrailingZeros($employee['other_benefit']),
            'insurance_paid_by_employer' => $this->withoutTrailingZeros($employee['employer_insurance']),
            'benefit_in_kind' => $this->withoutTrailingZeros($employee['benefit_in_kind']),
            'thr_bonus' => $this->withoutTrailingZeros($employee['thr_bonus']),
            'pension_contribution' => $this->withoutTrailingZeros($employee['employee_jht_jp']),
            'withholder_idtku' => $this->withholderIdtku($branch),
            'withholding_date' => $this->withholdingDate($employee),
        ];
    }

    /**
     * `GrossUpOpt = Yes` membuat Coretax mengabaikan `IncomeTaxBenefit` dan menghitung sendiri tunjangan yang
     * sama besar dengan PPh setahun. Itu hanya cocok bila tunjangan di payroll memang sama dengan PPh-nya.
     * Bila berbeda (lebih bayar di masa pajak terakhir, atau metode pajak berganti di tengah tahun), tunjangan
     * yang sudah dibayar ditulis apa adanya dengan `No` agar bruto di bukti potong sama dengan payroll.
     *
     * @param  array<string, mixed>  $employee
     */
    private function isGrossedUp(array $employee): bool
    {
        return $employee['tax_calculation_method'] === Pph21TerCalculator::METHOD_GROSS_UP
            && bccomp($employee['tax_allowance'], $this->withheld($employee), 2) === 0;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $employees
     *
     * @throws ApiErrorException 422 bila data wajib templat DJP belum lengkap atau bukan milik BPA1
     */
    private function assertReportable(Branch $branch, Collection $employees): void
    {
        $context = ['branch' => $branch->name, 'year' => $employees[0]['period_year']];

        if (blank($branch->npwp_16)) {
            throw $this->incomplete('coretax_export.bpa1_branch_npwp_missing', $context);
        }

        $checks = [
            'coretax_export.bpa1_not_permanent_employee' => fn (array $employee): bool => ! $employee['is_permanent_employee'],
            'coretax_export.bpa1_employee_identity_missing' => fn (array $employee): bool => $this->tin($employee) === null,
            'coretax_export.bpa1_position_missing' => fn (array $employee): bool => $employee['position'] === '',
            'coretax_export.bpa1_ptkp_not_reportable' => fn (array $employee): bool => preg_match(self::TAX_EXEMPTION_STATUS, $employee['ptkp_status']) !== 1,
        ];

        foreach ($checks as $message => $isIncomplete) {
            $this->assertNone($message, $employees->filter($isIncomplete), $context);
        }

        $withMissingMonths = $employees->filter(fn (array $employee): bool => $employee['missing_months'] !== []);
        $this->assertNone('coretax_export.bpa1_payroll_months_missing', $withMissingMonths, [
            ...$context,
            'months' => $withMissingMonths->pluck('missing_months')->flatten()->unique()->sort()->implode(', '),
        ]);

        $this->assertNone('coretax_export.bpa1_tax_mismatch', $employees->filter(
            fn (array $employee): bool => $this->differsFromWithheld($employee, $this->annualTax($employee)),
        ), $context);
    }

    /**
     * PPh 21 Pasal 17 atas seluruh penghasilan di bukti potong ini, seperti yang akan dihitung Coretax. Bila
     * berbeda dari potongan setahun di payroll, ada run yang belum disetujui, dibatalkan, atau dihitung sebelum
     * tanggal berhenti diisi, sehingga berkasnya akan salah.
     *
     * `taxable_gross` sudah memuat tunjangan gross-up, sehingga tidak di-gross-up lagi.
     *
     * @param  array<string, mixed>  $employee
     */
    private function annualTax(array $employee): string
    {
        return $this->pph21->calculateDecemberAnnualization(
            ytdTaxableGross: $employee['taxable_gross'],
            ytdEmployeeJhtJp: $employee['employee_jht_jp'],
            ytdPph21Paid: '0',
            monthsWorked: $employee['period_month'] - $employee['first_month'] + 1,
            ptkpCode: $employee['ptkp_status'],
            asOfDate: $this->withholdingDate($employee)->toDateString(),
        )['annual_tax'];
    }
}

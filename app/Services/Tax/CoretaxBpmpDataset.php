<?php

namespace App\Services\Tax;

use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Services\Hr\Pph21TerCalculator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Baris ekspor PPh 21 bulanan pegawai tetap untuk templat resmi DJP BPMP (#1948).
 *
 * Satu baris per karyawan dan masa pajak, dari baris {@see CoretaxBupot21Dataset}. Data wajib yang kosong
 * menghentikan ekspor dengan pesan yang menyebut cabang, karyawan, atau payroll run-nya.
 */
class CoretaxBpmpDataset extends CoretaxEmployeeSlipDataset
{
    /** Desember selalu masa pajak terakhir, yang dilaporkan lewat BPA1 (PER-11/PJ/2025 Pasal 7). */
    private const LAST_TAX_PERIOD_MONTH = 12;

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

        $employees = $employees->map(fn (array $employee): array => $this->withTer($employee));
        $this->assertWithheldAtTer($employees);

        return $employees->map(fn (array $employee): array => $this->row($branch, $employee));
    }

    protected function errorCode(): string
    {
        return 'coretax_export.bpmp_incomplete';
    }

    /**
     * @param  array<string, mixed>  $employee
     * @return array<string, mixed>
     */
    private function row(Branch $branch, array $employee): array
    {
        return [
            'tax_period_month' => $employee['period_month'],
            'tax_period_year' => $employee['period_year'],
            'counterpart_tin' => $this->tin($employee),
            'tax_exemption_status' => $this->taxExemptionStatus($employee),
            'position' => $employee['position'],
            'gross' => $this->withoutTrailingZeros($employee['taxable_gross']),
            'rate' => $this->withoutTrailingZeros($employee['ter_rate']),
            'withholder_idtku' => $this->withholderIdtku($branch),
            'withholding_date' => $this->withholdingDate($employee),
        ];
    }

    /**
     * Tarif TER dan PPh 21 atas seluruh penghasilan bulan itu. `taxable_gross` sudah memuat tunjangan
     * gross-up, sehingga tidak di-gross-up lagi.
     *
     * @param  array<string, mixed>  $employee
     * @return array<string, mixed>
     */
    private function withTer(array $employee): array
    {
        $ter = $this->pph21->calculateMonthlyTer(
            $employee['taxable_gross'],
            $employee['ptkp_status'],
            $this->withholdingDate($employee)->toDateString(),
        );

        return [...$employee, 'ter_rate' => $ter['rate_percent'], 'ter_pph21' => $ter['pph21']];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $employees
     *
     * @throws ApiErrorException 422 bila data wajib templat DJP belum lengkap atau bukan milik BPMP
     */
    private function assertReportable(Branch $branch, Collection $employees): void
    {
        if (blank($branch->npwp_16)) {
            throw $this->incomplete('coretax_export.bpmp_branch_npwp_missing', ['branch' => $branch->name]);
        }

        if ($employees[0]['period_month'] === self::LAST_TAX_PERIOD_MONTH) {
            throw $this->incomplete('coretax_export.bpmp_last_tax_period', ['branch' => $branch->name]);
        }

        $checks = [
            'coretax_export.bpmp_not_permanent_employee' => fn (array $employee): bool => ! $employee['is_permanent_employee'],
            'coretax_export.bpmp_employee_identity_missing' => fn (array $employee): bool => $this->tin($employee) === null,
            'coretax_export.bpmp_position_missing' => fn (array $employee): bool => $employee['position'] === '',
        ];

        foreach ($checks as $message => $isIncomplete) {
            $this->assertNone($message, $employees->filter($isIncomplete));
        }
    }

    /**
     * Coretax menghitung PPh dari `Gross` x `Rate`. Bila hasilnya berbeda dari potongan di payroll, item bulan
     * itu tidak lengkap (mis. run THR belum disetujui atau sudah diekspor), sehingga berkasnya akan salah.
     *
     * @param  Collection<int, array<string, mixed>>  $employees
     */
    private function assertWithheldAtTer(Collection $employees): void
    {
        $mismatched = $employees->filter(fn (array $employee): bool => $this->differsFromWithheld($employee, $employee['ter_pph21']));

        $this->assertNone('coretax_export.bpmp_tax_mismatch', $mismatched, [
            'runs' => $mismatched->pluck('payroll_run_numbers')->flatten()->unique()->implode(', '),
        ]);
    }

    /**
     * Daftar status DJP tidak memuat K/I (penghasilan istri digabung) karena status itu hanya dipakai di SPT
     * Tahunan. Kategori TER K/I/n sama dengan K/n, sehingga tarif dan PPh-nya tidak berubah.
     *
     * @param  array<string, mixed>  $employee
     */
    private function taxExemptionStatus(array $employee): string
    {
        return str_replace('K/I/', 'K/', $employee['ptkp_status']);
    }
}

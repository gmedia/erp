<?php

namespace App\Services\Hr;

use App\Exceptions\ApiErrorException;
use App\Models\BpjsRateConfig;

/**
 * Kalkulator iuran BPJS murni BCMath (T3A-PR4, #1037).
 *
 * - Tarif, plafon, dan flag pajak dibaca dari `bpjs_rate_configs` (bertanggal efektif).
 *   Tidak ada tarif yang di-hardcode di kode.
 * - Stateless: aman untuk Laravel Octane (tanpa state antar pemanggilan).
 * - Tanpa `(float)`: seluruh aritmetika memakai BCMath dengan skala eksplisit.
 * - Fail-closed: program yang dibutuhkan tapi tanpa konfigurasi berlaku pada tanggal
 *   tersebut -> 422 `bpjs.rate_config_missing`, bukan iuran nol diam-diam.
 */
class BpjsCalculator
{
    /** Skala internal perhitungan persentase & rupiah. */
    private const SCALE = 6;

    /** Pembulatan iuran ke satuan rupiah penuh. */
    private const MONEY_SCALE = 0;

    /** Program JKK, dipilih berdasarkan grup risiko usaha. */
    private const JKK_PROGRAMS = [
        'jkk_very_low',
        'jkk_low',
        'jkk_medium',
        'jkk_high',
        'jkk_very_high',
    ];

    /**
     * @param  string  $wage  Upah dasar bulanan (rupiah, desimal string)
     * @param  string  $asOfDate  Tanggal berlaku (Y-m-d)
     * @param  array{jkn?: bool, jht?: bool, jp?: bool, jkm?: bool, jkk?: bool}  $participation  Kepesertaan per program (default: ikut)
     * @param  string|null  $jkkProgram  Program JKK sesuai grup risiko, mis. `jkk_low` (wajib bila `jkk` ikut)
     * @return array{
     *     programs: list<array<string, mixed>>,
     *     taxable_employer_benefit: string,
     *     deductible_employee_contribution: string,
     *     total_employer: string,
     *     total_employee: string
     * }
     */
    public function calculate(
        string $wage,
        string $asOfDate,
        array $participation = [],
        ?string $jkkProgram = null,
    ): array {
        $this->assertNonNegativeDecimal($wage, 'wage');

        $programs = [];

        foreach (['jkn', 'jht', 'jp', 'jkm'] as $program) {
            if (($participation[$program] ?? true) === false) {
                continue;
            }

            $programs[] = $this->calculateProgram($program, $wage, $asOfDate);
        }

        if (($participation['jkk'] ?? true) !== false) {
            if ($jkkProgram === null || ! in_array($jkkProgram, self::JKK_PROGRAMS, true)) {
                throw ApiErrorException::translated(422, 'bpjs.jkk_risk_group_invalid', 'bpjs.jkk_risk_group_invalid');
            }

            $programs[] = $this->calculateProgram($jkkProgram, $wage, $asOfDate);
        }

        return $this->summarize($programs);
    }

    /**
     * @return array<string, mixed>
     */
    private function calculateProgram(string $program, string $wage, string $asOfDate): array
    {
        $config = $this->resolveConfig($program, $asOfDate);

        $base = $config->wage_cap !== null && bccomp($wage, (string) $config->wage_cap, self::SCALE) === 1
            ? (string) $config->wage_cap
            : $wage;

        $employerAmount = $this->percentOf($base, (string) $config->employer_rate_percent);
        $employeeAmount = $this->percentOf($base, (string) $config->employee_rate_percent);

        return [
            'program' => $config->program,
            'name' => $config->name,
            'wage_base' => $base,
            'wage_cap' => $config->wage_cap !== null ? (string) $config->wage_cap : null,
            'employer_rate_percent' => (string) $config->employer_rate_percent,
            'employee_rate_percent' => (string) $config->employee_rate_percent,
            'employer_amount' => $employerAmount,
            'employee_amount' => $employeeAmount,
            'employer_is_taxable_object' => (bool) $config->employer_is_taxable_object,
            'employee_is_tax_deductible' => (bool) $config->employee_is_tax_deductible,
        ];
    }

    /**
     * Konfigurasi aktif untuk program pada tanggal tertentu. Terbaru yang paling dulu berlaku dipilih
     * bila dua baris tumpang tindih (validasi CRUD mencegah itu, ini pengaman tambahan).
     */
    private function resolveConfig(string $program, string $asOfDate): BpjsRateConfig
    {
        $config = BpjsRateConfig::query()
            ->where('program', $program)
            ->effectiveOn($asOfDate)
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();

        if ($config === null) {
            throw ApiErrorException::translated(422, 'bpjs.rate_config_missing', 'bpjs.rate_config_missing', [
                'program' => $program,
                'date' => $asOfDate,
            ]);
        }

        return $config;
    }

    /**
     * @param  list<array<string, mixed>>  $programs
     * @return array{
     *     programs: list<array<string, mixed>>,
     *     taxable_employer_benefit: string,
     *     deductible_employee_contribution: string,
     *     total_employer: string,
     *     total_employee: string
     * }
     */
    private function summarize(array $programs): array
    {
        $taxableEmployer = '0';
        $deductibleEmployee = '0';
        $totalEmployer = '0';
        $totalEmployee = '0';

        foreach ($programs as $row) {
            $totalEmployer = bcadd($totalEmployer, $row['employer_amount'], self::MONEY_SCALE);
            $totalEmployee = bcadd($totalEmployee, $row['employee_amount'], self::MONEY_SCALE);

            if ($row['employer_is_taxable_object']) {
                $taxableEmployer = bcadd($taxableEmployer, $row['employer_amount'], self::MONEY_SCALE);
            }

            if ($row['employee_is_tax_deductible']) {
                $deductibleEmployee = bcadd($deductibleEmployee, $row['employee_amount'], self::MONEY_SCALE);
            }
        }

        return [
            'programs' => $programs,
            'taxable_employer_benefit' => $taxableEmployer,
            'deductible_employee_contribution' => $deductibleEmployee,
            'total_employer' => $totalEmployer,
            'total_employee' => $totalEmployee,
        ];
    }

    /**
     * Persentase -> rupiah, dibulatkan ke atas ke rupiah penuh (konvensi iuran BPJS).
     */
    private function percentOf(string $base, string $ratePercent): string
    {
        $raw = bcdiv(bcmul($base, $ratePercent, self::SCALE), '100', self::SCALE);

        return $this->roundUp($raw);
    }

    private function roundUp(string $value): string
    {
        $truncated = bcadd($value, '0', self::MONEY_SCALE);

        return bccomp($value, $truncated, self::SCALE) === 1
            ? bcadd($truncated, '1', self::MONEY_SCALE)
            : $truncated;
    }

    private function assertNonNegativeDecimal(string $value, string $field): void
    {
        if (! preg_match('/^\d+(\.\d+)?$/', $value)) {
            throw ApiErrorException::translated(422, 'bpjs.invalid_amount', 'bpjs.invalid_amount', ['field' => $field]);
        }
    }
}

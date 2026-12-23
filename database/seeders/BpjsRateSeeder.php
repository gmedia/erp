<?php

namespace Database\Seeders;

use App\Models\BpjsRateConfig;
use Illuminate\Database\Seeder;

/**
 * Tarif BPJS Ketenagakerjaan & Kesehatan (T3A-PR4, #1037).
 *
 * - JKN (Kesehatan): 4% perusahaan / 1% karyawan, plafon upah 12.000.000.
 * - JHT: 3,7% perusahaan / 2% karyawan, tanpa plafon.
 * - JP: 2% perusahaan / 1% karyawan, plafon 10.547.400, lalu 11.086.300 sejak 1 Maret 2026.
 *   Plafon baru selalu ditambahkan sebagai baris baru dan baris lama hanya diberi tanggal akhir,
 *   supaya payroll bulan sebelumnya tetap memakai plafon saat itu.
 * - JKM: 0,3% perusahaan, tanpa iuran karyawan.
 * - JKK: 5 tingkat risiko (0,24% / 0,54% / 0,89% / 1,27% / 1,74%), tanpa iuran karyawan.
 *
 * Sifat pajak: iuran JKN, JKK, JKM dari perusahaan adalah objek pajak (taxable benefit);
 * iuran JHT dan JP karyawan dapat dikurangkan dari penghasilan bruto (deductible).
 *
 * Idempoten: upsert per (program, effective_from).
 */
class BpjsRateSeeder extends Seeder
{
    private const EFFECTIVE_FROM = '2024-01-01';

    public function run(): void
    {
        foreach ($this->rates() as $rate) {
            $rate += ['effective_from' => self::EFFECTIVE_FROM, 'effective_to' => null, 'is_active' => true];

            BpjsRateConfig::query()->updateOrCreate(
                [
                    'program' => $rate['program'],
                    'effective_from' => $rate['effective_from'],
                ],
                $rate,
            );
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rates(): array
    {
        $pension = [
            'program' => 'jp',
            'name' => 'Jaminan Pensiun (JP)',
            'employer_rate_percent' => '2.0000',
            'employee_rate_percent' => '1.0000',
            'employer_is_taxable_object' => false,
            'employee_is_tax_deductible' => true,
        ];

        return [
            [
                'program' => 'jkn',
                'name' => 'BPJS Kesehatan (JKN)',
                'employer_rate_percent' => '4.0000',
                'employee_rate_percent' => '1.0000',
                'wage_cap' => '12000000.00',
                'employer_is_taxable_object' => true,
                'employee_is_tax_deductible' => false,
            ],
            [
                'program' => 'jht',
                'name' => 'Jaminan Hari Tua (JHT)',
                'employer_rate_percent' => '3.7000',
                'employee_rate_percent' => '2.0000',
                'wage_cap' => null,
                'employer_is_taxable_object' => false,
                'employee_is_tax_deductible' => true,
            ],
            [...$pension, 'wage_cap' => '10547400.00', 'effective_to' => '2026-02-28'],
            [...$pension, 'wage_cap' => '11086300.00', 'effective_from' => '2026-03-01'],
            [
                'program' => 'jkm',
                'name' => 'Jaminan Kematian (JKM)',
                'employer_rate_percent' => '0.3000',
                'employee_rate_percent' => '0.0000',
                'wage_cap' => null,
                'employer_is_taxable_object' => true,
                'employee_is_tax_deductible' => false,
            ],
            [
                'program' => 'jkk_very_low',
                'name' => 'JKK Risiko Sangat Rendah',
                'employer_rate_percent' => '0.2400',
                'employee_rate_percent' => '0.0000',
                'wage_cap' => null,
                'employer_is_taxable_object' => true,
                'employee_is_tax_deductible' => false,
            ],
            [
                'program' => 'jkk_low',
                'name' => 'JKK Risiko Rendah',
                'employer_rate_percent' => '0.5400',
                'employee_rate_percent' => '0.0000',
                'wage_cap' => null,
                'employer_is_taxable_object' => true,
                'employee_is_tax_deductible' => false,
            ],
            [
                'program' => 'jkk_medium',
                'name' => 'JKK Risiko Sedang',
                'employer_rate_percent' => '0.8900',
                'employee_rate_percent' => '0.0000',
                'wage_cap' => null,
                'employer_is_taxable_object' => true,
                'employee_is_tax_deductible' => false,
            ],
            [
                'program' => 'jkk_high',
                'name' => 'JKK Risiko Tinggi',
                'employer_rate_percent' => '1.2700',
                'employee_rate_percent' => '0.0000',
                'wage_cap' => null,
                'employer_is_taxable_object' => true,
                'employee_is_tax_deductible' => false,
            ],
            [
                'program' => 'jkk_very_high',
                'name' => 'JKK Risiko Sangat Tinggi',
                'employer_rate_percent' => '1.7400',
                'employee_rate_percent' => '0.0000',
                'wage_cap' => null,
                'employer_is_taxable_object' => true,
                'employee_is_tax_deductible' => false,
            ],
        ];
    }
}

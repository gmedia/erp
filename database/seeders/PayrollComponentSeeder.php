<?php

namespace Database\Seeders;

use App\Models\PayrollComponent;
use Illuminate\Database\Seeder;

/**
 * Komponen gaji standar (T3A-PR4, #1037). Idempoten: upsert berdasarkan `code`.
 */
class PayrollComponentSeeder extends Seeder
{
    public function run(): void
    {
        $components = [
            [
                'code' => 'BASIC_SALARY',
                'name' => 'Gaji Pokok',
                'type' => 'earning',
                'is_taxable' => true,
                'is_bpjs_kesehatan_base' => true,
                'is_bpjs_ketenagakerjaan_base' => true,
                'is_fixed_allowance' => true,
                'calculation_type' => 'fixed',
                'sort_order' => 10,
            ],
            [
                'code' => 'POSITION_ALLOWANCE',
                'name' => 'Tunjangan Jabatan',
                'type' => 'earning',
                'is_taxable' => true,
                'is_bpjs_kesehatan_base' => true,
                'is_bpjs_ketenagakerjaan_base' => true,
                'is_fixed_allowance' => true,
                'calculation_type' => 'fixed',
                'sort_order' => 20,
            ],
            [
                'code' => 'TRANSPORT_ALLOWANCE',
                'name' => 'Tunjangan Transportasi',
                'type' => 'earning',
                'is_taxable' => true,
                'is_bpjs_kesehatan_base' => false,
                'is_bpjs_ketenagakerjaan_base' => false,
                'is_fixed_allowance' => true,
                'calculation_type' => 'prorated',
                'sort_order' => 30,
            ],
            [
                'code' => 'MEAL_ALLOWANCE',
                'name' => 'Tunjangan Makan',
                'type' => 'benefit_in_kind',
                'is_taxable' => false,
                'is_bpjs_kesehatan_base' => false,
                'is_bpjs_ketenagakerjaan_base' => false,
                'is_fixed_allowance' => true,
                'calculation_type' => 'prorated',
                'sort_order' => 40,
            ],
            [
                'code' => 'OVERTIME',
                'name' => 'Lembur',
                'type' => 'earning',
                'is_taxable' => true,
                'is_bpjs_kesehatan_base' => false,
                'is_bpjs_ketenagakerjaan_base' => false,
                'is_fixed_allowance' => false,
                'calculation_type' => 'overtime',
                'sort_order' => 50,
            ],
            [
                'code' => 'THR',
                'name' => 'Tunjangan Hari Raya',
                'type' => 'earning',
                'is_taxable' => true,
                'is_bpjs_kesehatan_base' => false,
                'is_bpjs_ketenagakerjaan_base' => false,
                'is_fixed_allowance' => false,
                'calculation_type' => 'manual',
                'sort_order' => 60,
            ],
            [
                'code' => 'BONUS',
                'name' => 'Bonus',
                'type' => 'earning',
                'is_taxable' => true,
                'is_bpjs_kesehatan_base' => false,
                'is_bpjs_ketenagakerjaan_base' => false,
                'is_fixed_allowance' => false,
                'calculation_type' => 'manual',
                'sort_order' => 70,
            ],
            [
                'code' => 'LATE_DEDUCTION',
                'name' => 'Potongan Keterlambatan',
                'type' => 'deduction',
                'is_taxable' => false,
                'is_bpjs_kesehatan_base' => false,
                'is_bpjs_ketenagakerjaan_base' => false,
                'is_fixed_allowance' => false,
                'calculation_type' => 'manual',
                'sort_order' => 80,
            ],
            [
                'code' => 'LOAN_DEDUCTION',
                'name' => 'Potongan Pinjaman Karyawan',
                'type' => 'deduction',
                'is_taxable' => false,
                'is_bpjs_kesehatan_base' => false,
                'is_bpjs_ketenagakerjaan_base' => false,
                'is_fixed_allowance' => false,
                'calculation_type' => 'manual',
                'sort_order' => 90,
            ],
        ];

        foreach ($components as $component) {
            PayrollComponent::query()->updateOrCreate(
                ['code' => $component['code']],
                array_merge($component, ['is_active' => true]),
            );
        }
    }
}

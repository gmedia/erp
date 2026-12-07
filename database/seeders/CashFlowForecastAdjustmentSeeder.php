<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\CashFlowForecastAdjustment;
use App\Models\Company;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Penyesuaian manual proyeksi arus kas (T3B-PR3, #1047).
 *
 * Idempoten: kunci alami = (branch, scenario, direction, expected_date, description).
 * Tanggal dihitung relatif terhadap hari ini agar item selalu berada dalam horizon 90 hari.
 * Tidak memakai brand/tenant: perusahaan & cabang diambil dari data yang sudah ada.
 */
class CashFlowForecastAdjustmentSeeder extends Seeder
{
    public function run(): void
    {
        $companyId = Company::query()->value('id');
        $branchId = Branch::query()->orderBy('id')->value('id');

        if ($branchId === null) {
            return;
        }

        $today = Carbon::today();

        $items = [
            [
                'scenario' => CashFlowForecastAdjustment::SCENARIO_BASE,
                'direction' => CashFlowForecastAdjustment::DIRECTION_OUTFLOW,
                'category' => 'tax_installment',
                'expected_date' => $today->copy()->addDays(14),
                'amount' => '12500000.00',
                'description' => 'Angsuran PPh Pasal 25 bulanan',
            ],
            [
                'scenario' => CashFlowForecastAdjustment::SCENARIO_BASE,
                'direction' => CashFlowForecastAdjustment::DIRECTION_OUTFLOW,
                'category' => 'capex',
                'expected_date' => $today->copy()->addDays(35),
                'amount' => '45000000.00',
                'description' => 'Pengadaan perangkat operasional kantor cabang',
            ],
            [
                'scenario' => CashFlowForecastAdjustment::SCENARIO_PESSIMISTIC,
                'direction' => CashFlowForecastAdjustment::DIRECTION_OUTFLOW,
                'category' => 'loan_repayment',
                'expected_date' => $today->copy()->addDays(21),
                'amount' => '8750000.00',
                'description' => 'Angsuran pinjaman kendaraan operasional',
            ],
            [
                'scenario' => CashFlowForecastAdjustment::SCENARIO_OPTIMISTIC,
                'direction' => CashFlowForecastAdjustment::DIRECTION_INFLOW,
                'category' => 'other',
                'expected_date' => $today->copy()->addDays(50),
                'amount' => '15000000.00',
                'description' => 'Pencairan klaim asuransi aset gudang',
            ],
        ];

        foreach ($items as $item) {
            CashFlowForecastAdjustment::query()->updateOrCreate(
                [
                    'branch_id' => $branchId,
                    'scenario' => $item['scenario'],
                    'direction' => $item['direction'],
                    'expected_date' => $item['expected_date']->toDateString(),
                    'description' => $item['description'],
                ],
                [
                    'company_id' => $companyId,
                    'category' => $item['category'],
                    'currency' => 'IDR',
                    'amount' => $item['amount'],
                    'is_active' => true,
                ],
            );
        }
    }
}

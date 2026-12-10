<?php

use App\DTOs\BusinessHealthCheck\BhcDimensionResult;
use App\DTOs\BusinessHealthCheck\BhcIndicatorResult;
use App\DTOs\BusinessHealthCheck\BhcMetricSnapshot;
use App\Services\BusinessHealthCheck\LiquidityDimensionCalculator;
use App\Services\BusinessHealthCheck\ProfitabilityDimensionCalculator;
use App\Services\BusinessHealthCheck\SolvencyDimensionCalculator;

uses()->group('business-health-check');

/**
 * Snapshot "sangat sehat" tingkat perusahaan (31 hari); tiap test menimpa field yang relevan.
 *
 * @param  array<string, mixed>  $o
 */
function bhcSnap(array $o = []): BhcMetricSnapshot
{
    return new BhcMetricSnapshot(...array_merge([
        'companyId' => 1, 'branchId' => null, 'periodStart' => '2026-03-01', 'periodEnd' => '2026-03-31',
        'hasLedgerData' => true, 'cash' => '100000.00', 'currentAssets' => '300000.00', 'totalAssets' => '420000.00',
        'openingTotalAssets' => '380000.00', 'averageTotalAssets' => '400000.00', 'currentLiabilities' => '20000.00',
        'totalLiabilities' => '30000.00', 'equity' => '300000.00', 'revenue' => '100000.00', 'cogs' => '40000.00',
        'operatingExpense' => '20000.00', 'depreciationExpense' => '5000.00', 'payrollExpense' => '10000.00',
        'netIncome' => '40000.00', 'cashInflow' => '150000.00', 'cashOutflow' => '100000.00', 'hasComparison' => true,
        'comparisonRevenue' => '80000.00', 'comparisonCogs' => '40000.00', 'comparisonNetIncome' => '20000.00',
        'comparisonNetCashFlow' => '40000.00', 'cashOutflow90Days' => '90000.00', 'averageDailyCashOutflow' => '1000.00',
        'receivablesTotal' => '10000.00', 'receivablesOverdue30' => '0.00', 'payablesTotal' => '5000.00',
        'payablesOverdue30' => '0.00', 'activeEmployees' => 10, 'previousMonthClosed' => true,
        'cashAccountsTotal' => 1, 'cashAccountsReconciled' => 1, 'fixedAssetsGrossCost' => '100000.00',
        'fixedAssetsNetBookValue' => '70000.00', 'budgetRevenueTarget' => '90000.00',
    ], $o));
}

function bhcIndicator(BhcDimensionResult $d, string $code): BhcIndicatorResult
{
    foreach ($d->indicators as $i) {
        if ($i->code === $code) {
            return $i;
        }
    }

    throw new RuntimeException("Indikator {$code} tidak ditemukan");
}

function bhcLiquidity(array $o = []): BhcDimensionResult
{
    return (new LiquidityDimensionCalculator)->calculate(bhcSnap($o));
}

function bhcProfitability(array $o = []): BhcDimensionResult
{
    return (new ProfitabilityDimensionCalculator)->calculate(bhcSnap($o));
}

function bhcSolvency(array $o = []): BhcDimensionResult
{
    return (new SolvencyDimensionCalculator)->calculate(bhcSnap($o));
}

it('menilai seluruh 13 indikator D1/D2/D4 sangat sehat dengan skor 100', function (): void {
    $dims = [bhcLiquidity(), bhcProfitability(), bhcSolvency()];

    $codes = [];
    foreach ($dims as $d) {
        foreach ($d->indicators as $i) {
            $codes[] = $i->code;
            expect($i->status)->toBe('very_healthy', $i->code)->and($i->score)->toBe('100.00', $i->code);
        }
        expect($d->score)->toBe('100.00')->and($d->activeWeightCoveragePct)->toBe('100.00');
    }

    expect($codes)->toBe(['KES-01', 'KES-02', 'KES-03', 'KES-04', 'PRO-01', 'PRO-02', 'PRO-03', 'PRO-04', 'PRO-05', 'SOL-01', 'SOL-02', 'SOL-03', 'SOL-04'])
        ->and(array_map(fn ($d) => $d->defaultWeightPct, $dims))->toBe(['20.00', '20.00', '15.00'])
        ->and(array_map(fn ($d) => $d->key, $dims))->toBe(['liquidity', 'profitability', 'solvency']);
});

it('menghitung nilai mentah dengan BCMath dan mengekspor toArray', function (): void {
    $l = bhcLiquidity();
    $p = bhcProfitability();

    expect(bhcIndicator($l, 'KES-01')->rawValue)->toBe('100.00')
        ->and(bhcIndicator($l, 'KES-02')->rawValue)->toBe('15.00')
        ->and(bhcIndicator($l, 'KES-03')->rawValue)->toBe('3.10')
        ->and(bhcIndicator($l, 'KES-04')->rawValue)->toBe('50000.00')
        ->and(bhcIndicator($p, 'PRO-01')->rawValue)->toBe('60.00')
        ->and(bhcIndicator($p, 'PRO-02')->rawValue)->toBe('40.00')
        ->and(bhcIndicator($p, 'PRO-03')->rawValue)->toBe('117.74')
        ->and(bhcIndicator($p, 'PRO-04')->rawValue)->toBe('100.00')
        ->and(bhcIndicator($p, 'PRO-05')->rawValue)->toBe('111.11')
        ->and($l->toArray()['indicators'][0])->toMatchArray(['code' => 'KES-01', 'dimension_key' => 'liquidity', 'weight_pct' => '30.00', 'unit' => 'days']);
});

it('KES-01 memetakan runway kas dan aman terhadap pengeluaran harian nol', function (): void {
    $kes = fn (array $o) => bhcIndicator(bhcLiquidity($o), 'KES-01');

    expect($kes(['cash' => '0.00'])->status)->toBe('critical')
        ->and($kes(['cash' => '-50.00'])->score)->toBe('20.00')
        ->and($kes(['cash' => '5000.00'])->status)->toBe('critical')
        ->and($kes(['cash' => '8000.00'])->status)->toBe('watch')
        ->and($kes(['cash' => '20000.00'])->status)->toBe('needs_attention')
        ->and($kes(['cash' => '45000.00'])->status)->toBe('healthy')
        ->and($kes(['averageDailyCashOutflow' => '0.00'])->status)->toBe('very_healthy')
        ->and($kes(['averageDailyCashOutflow' => '0.00'])->rawValue)->toBeNull()
        ->and($kes(['cash' => '0.00', 'averageDailyCashOutflow' => '0.00'])->status)->toBe('critical');
});

it('KES-02 menangani pembagi nol dan rasio rendah', function (): void {
    $kes = fn (array $o) => bhcIndicator(bhcLiquidity($o), 'KES-02');

    expect($kes(['currentLiabilities' => '0.00'])->status)->toBe('very_healthy')
        ->and($kes(['currentLiabilities' => '0.00', 'currentAssets' => '0.00'])->status)->toBe('not_applicable')
        ->and($kes(['currentLiabilities' => '0.00', 'currentAssets' => '0.00'])->score)->toBeNull()
        ->and($kes(['currentAssets' => '10000.00'])->rawValue)->toBe('0.50')
        ->and($kes(['currentAssets' => '10000.00'])->status)->toBe('critical')
        ->and($kes(['currentAssets' => '24000.00'])->status)->toBe('needs_attention')
        ->and($kes(['currentAssets' => '32000.00'])->status)->toBe('healthy');
});

it('KES-03 menggabungkan DSO dan porsi piutang overdue', function (): void {
    $kes = fn (array $o) => bhcIndicator(bhcLiquidity($o), 'KES-03');

    expect($kes(['revenue' => '0.00', 'receivablesTotal' => '0.00'])->status)->toBe('not_applicable')
        ->and($kes(['revenue' => '0.00'])->status)->toBe('critical')
        ->and($kes(['receivablesTotal' => '60000.00', 'receivablesOverdue30' => '30000.00'])->status)->toBe('critical')
        ->and($kes(['receivablesTotal' => '60000.00'])->rawValue)->toBe('18.60')
        ->and($kes(['receivablesTotal' => '60000.00'])->status)->toBe('healthy')
        ->and($kes(['receivablesTotal' => '10000.00', 'receivablesOverdue30' => '2000.00'])->status)->toBe('needs_attention')
        ->and($kes(['receivablesTotal' => '0.00'])->status)->toBe('very_healthy');
});

it('KES-04 menilai arus kas operasional bersih dan pertumbuhannya', function (): void {
    $kes = fn (array $o) => bhcIndicator(bhcLiquidity($o), 'KES-04');

    expect($kes(['cashInflow' => '50000.00'])->status)->toBe('critical')
        ->and($kes(['cashInflow' => '95000.00', 'comparisonNetCashFlow' => '-20000.00'])->status)->toBe('watch')
        ->and($kes(['cashInflow' => '100000.00'])->status)->toBe('watch')
        ->and($kes(['hasComparison' => false])->status)->toBe('healthy')
        ->and($kes(['comparisonNetCashFlow' => '0.00'])->status)->toBe('very_healthy')
        ->and($kes(['comparisonNetCashFlow' => '-5.00'])->status)->toBe('very_healthy')
        ->and($kes(['comparisonNetCashFlow' => '100000.00'])->status)->toBe('needs_attention')
        ->and($kes(['comparisonNetCashFlow' => '60000.00'])->status)->toBe('healthy');
});

it('PRO-01..03 menandai tidak berlaku saat tanpa pendapatan atau aset dan memetakan tier', function (): void {
    $p = bhcProfitability(['revenue' => '0.00', 'averageTotalAssets' => '0.00']);
    expect(bhcIndicator($p, 'PRO-01')->status)->toBe('not_applicable')
        ->and(bhcIndicator($p, 'PRO-02')->status)->toBe('not_applicable')
        ->and(bhcIndicator($p, 'PRO-03')->status)->toBe('not_applicable');

    $weak = bhcProfitability(['cogs' => '98000.00', 'netIncome' => '-3000.00', 'averageTotalAssets' => '4000000.00']);
    expect(bhcIndicator($weak, 'PRO-01')->status)->toBe('critical')
        ->and(bhcIndicator($weak, 'PRO-02')->rawValue)->toBe('-3.00')
        ->and(bhcIndicator($weak, 'PRO-02')->status)->toBe('critical')
        ->and(bhcIndicator($weak, 'PRO-03')->status)->toBe('critical');
});

it('PRO-04 aman saat laba periode pembanding nol atau negatif', function (): void {
    $pro = fn (array $o) => bhcIndicator(bhcProfitability($o), 'PRO-04');

    expect($pro(['hasComparison' => false])->status)->toBe('not_applicable')
        ->and($pro(['comparisonNetIncome' => '-20000.00', 'netIncome' => '10000.00'])->rawValue)->toBe('150.00')
        ->and($pro(['comparisonNetIncome' => '-20000.00', 'netIncome' => '10000.00'])->status)->toBe('very_healthy')
        ->and($pro(['comparisonNetIncome' => '-20000.00', 'netIncome' => '-40000.00'])->rawValue)->toBe('-100.00')
        ->and($pro(['comparisonNetIncome' => '-20000.00', 'netIncome' => '-40000.00'])->status)->toBe('critical')
        ->and($pro(['comparisonNetIncome' => '0.00'])->status)->toBe('very_healthy')
        ->and($pro(['comparisonNetIncome' => '0.00'])->rawValue)->toBeNull()
        ->and($pro(['comparisonNetIncome' => '0.00', 'netIncome' => '-5.00'])->status)->toBe('critical')
        ->and($pro(['comparisonNetIncome' => '0.00', 'netIncome' => '0.00'])->status)->toBe('not_applicable')
        ->and($pro(['comparisonNetIncome' => '40000.00', 'netIncome' => '42000.00'])->status)->toBe('healthy')
        ->and($pro(['comparisonNetIncome' => '40000.00', 'netIncome' => '38000.00'])->status)->toBe('needs_attention');
});

it('PRO-05 memakai Budget aktif dan fallback rasio penutupan beban tanpa Budget', function (): void {
    $pro = fn (array $o) => bhcIndicator(bhcProfitability($o), 'PRO-05');

    expect($pro(['budgetRevenueTarget' => '200000.00'])->rawValue)->toBe('50.00')
        ->and($pro(['budgetRevenueTarget' => '200000.00'])->status)->toBe('critical')
        ->and($pro(['budgetRevenueTarget' => '200000.00'])->metadata['source'])->toBe('budget')
        ->and($pro(['budgetRevenueTarget' => '103000.00'])->status)->toBe('healthy')
        ->and($pro(['budgetRevenueTarget' => null])->metadata['source'])->toBe('break_even_fallback')
        ->and($pro(['budgetRevenueTarget' => null])->rawValue)->toBe('3.00')
        ->and($pro(['budgetRevenueTarget' => null])->status)->toBe('very_healthy')
        ->and($pro(['budgetRevenueTarget' => null, 'cogs' => '90000.00'])->rawValue)->toBe('0.50')
        ->and($pro(['budgetRevenueTarget' => null, 'cogs' => '90000.00'])->status)->toBe('watch')
        ->and($pro(['budgetRevenueTarget' => null, 'operatingExpense' => '0.00'])->status)->toBe('very_healthy')
        ->and($pro(['budgetRevenueTarget' => null, 'operatingExpense' => '0.00', 'revenue' => '0.00', 'cogs' => '0.00'])->status)->toBe('not_applicable');
});

it('SOL-01 tidak berlaku pada cabang tanpa ekuitas dan kritis pada perusahaan berekuitas negatif', function (): void {
    $sol = fn (array $o) => bhcIndicator(bhcSolvency($o), 'SOL-01');

    $branch = $sol(['branchId' => 5, 'equity' => null]);
    expect($branch->status)->toBe('not_applicable')
        ->and($branch->score)->toBeNull()
        ->and($sol(['branchId' => 5, 'equity' => '0.00'])->status)->toBe('not_applicable')
        ->and($sol(['equity' => '-1000.00'])->status)->toBe('critical')
        ->and($sol(['equity' => '-1000.00'])->score)->toBe('20.00')
        ->and($sol(['equity' => '0.00'])->status)->toBe('critical')
        ->and($sol(['equity' => '0.00', 'totalLiabilities' => '0.00'])->status)->toBe('not_applicable')
        ->and($sol(['totalLiabilities' => '750000.00'])->rawValue)->toBe('2.50')
        ->and($sol(['totalLiabilities' => '750000.00'])->status)->toBe('watch')
        ->and($sol(['totalLiabilities' => '300000.00'])->status)->toBe('healthy');
});

it('SOL-02 menilai AP overdue dan porsi utang lancar tanpa pembagi nol', function (): void {
    $sol = fn (array $o) => bhcIndicator(bhcSolvency($o), 'SOL-02');

    expect($sol(['payablesTotal' => '0.00', 'totalLiabilities' => '0.00', 'currentLiabilities' => '0.00'])->status)->toBe('not_applicable')
        ->and($sol(['payablesTotal' => '10000.00', 'payablesOverdue30' => '5000.00'])->status)->toBe('critical')
        ->and($sol(['payablesTotal' => '10000.00', 'payablesOverdue30' => '900.00'])->status)->toBe('healthy')
        ->and($sol(['payablesTotal' => '0.00', 'currentLiabilities' => '30000.00'])->status)->toBe('healthy')
        ->and($sol(['payablesTotal' => '0.00'])->rawValue)->toBe('0.00');
});

it('SOL-03 tidak berlaku tanpa aset tetap dan menilai rasio nilai buku', function (): void {
    $sol = fn (array $o) => bhcIndicator(bhcSolvency($o), 'SOL-03');

    expect($sol(['fixedAssetsGrossCost' => '0.00', 'fixedAssetsNetBookValue' => '0.00'])->status)->toBe('not_applicable')
        ->and($sol(['fixedAssetsNetBookValue' => '40000.00'])->status)->toBe('healthy')
        ->and($sol(['fixedAssetsNetBookValue' => '30000.00'])->status)->toBe('needs_attention')
        ->and($sol(['fixedAssetsNetBookValue' => '5000.00'])->status)->toBe('critical');
});

it('SOL-04 aman terhadap kewajiban nol dan menilai cakupan DSCR proxy', function (): void {
    $sol = fn (array $o) => bhcIndicator(bhcSolvency($o), 'SOL-04');

    expect($sol(['currentLiabilities' => '0.00'])->status)->toBe('very_healthy')
        ->and($sol(['currentLiabilities' => '0.00', 'operatingExpense' => '60000.00', 'depreciationExpense' => '0.00'])->status)->toBe('not_applicable')
        ->and($sol(['currentLiabilities' => '45000.00'])->rawValue)->toBe('1.00')
        ->and($sol(['currentLiabilities' => '45000.00'])->status)->toBe('needs_attention')
        ->and($sol(['currentLiabilities' => '30000.00'])->status)->toBe('healthy')
        ->and($sol(['currentLiabilities' => '200000.00'])->status)->toBe('critical');
});

it('meredistribusikan bobot proporsional D4 saat SOL-03 tidak berlaku', function (): void {
    $d = bhcSolvency([
        'fixedAssetsGrossCost' => '0.00', 'fixedAssetsNetBookValue' => '0.00',
        'payablesTotal' => '10000.00', 'payablesOverdue30' => '5000.00',
    ]);

    expect(bhcIndicator($d, 'SOL-03')->status)->toBe('not_applicable')
        ->and(bhcIndicator($d, 'SOL-02')->status)->toBe('critical')
        ->and($d->activeWeightCoveragePct)->toBe('80.00')
        // (100*30 + 20*25 + 100*25) / 80 = 75.00
        ->and($d->score)->toBe('75.00');
});

it('D4 pada cabang menggugurkan SOL-01 dan menormalkan bobot SOL-02..04', function (): void {
    $d = bhcSolvency(['branchId' => 7, 'equity' => null]);

    expect(bhcIndicator($d, 'SOL-01')->status)->toBe('not_applicable')
        ->and($d->activeWeightCoveragePct)->toBe('70.00')
        ->and($d->score)->toBe('100.00');
});

it('dimensi bernilai null bila bobot indikator berdata di bawah 50%', function (): void {
    $d = bhcSolvency([
        'branchId' => 7, 'equity' => null, 'fixedAssetsGrossCost' => '0.00',
        'payablesTotal' => '0.00', 'totalLiabilities' => '0.00', 'currentLiabilities' => '0.00',
    ]);

    expect($d->activeWeightCoveragePct)->toBe('25.00')
        ->and($d->score)->toBeNull()
        ->and($d->toArray()['score'])->toBeNull();

    $half = bhcSolvency(['branchId' => 7, 'equity' => null, 'fixedAssetsGrossCost' => '0.00']);
    expect($half->activeWeightCoveragePct)->toBe('50.00')->and($half->score)->toBe('100.00');
});

it('D1 kondisi kritis menghasilkan skor dimensi rendah dengan BCMath', function (): void {
    $d = bhcLiquidity([
        'cash' => '0.00', 'currentAssets' => '10000.00', 'cashInflow' => '50000.00',
        'receivablesTotal' => '60000.00', 'receivablesOverdue30' => '30000.00',
    ]);

    // KES-01..04 semuanya kritis → 20.00
    expect(array_map(fn ($i) => $i->status, $d->indicators))->toBe(['critical', 'critical', 'critical', 'critical'])
        ->and($d->score)->toBe('20.00');
});

it('SOL-01 selalu tidak berlaku pada cabang walau snapshot cabang membawa ekuitas non-nol atau negatif', function (): void {
    $sol = fn (array $o) => bhcIndicator(bhcSolvency($o), 'SOL-01');

    expect($sol(['branchId' => 5, 'equity' => '250000.00'])->status)->toBe('not_applicable')
        ->and($sol(['branchId' => 5, 'equity' => '-1000.00'])->status)->toBe('not_applicable')
        ->and($sol(['branchId' => 5, 'equity' => '-1000.00'])->score)->toBeNull();
});

it('periodDays memakai selisih hari integer inklusif', function (): void {
    expect(bhcSnap()->periodDays())->toBe(31)
        ->and(bhcSnap(['periodStart' => '2026-01-01', 'periodEnd' => '2026-12-31'])->periodDays())->toBe(365)
        ->and(bhcSnap(['periodStart' => '2026-03-31', 'periodEnd' => '2026-03-01'])->periodDays())->toBe(1);
});

<?php

use App\DTOs\BusinessHealthCheck\BhcComplianceMetrics;
use App\DTOs\BusinessHealthCheck\BhcIndicatorResult;
use App\DTOs\BusinessHealthCheck\BhcOperationalMetrics;
use App\DTOs\BusinessHealthCheck\BhcWorkforceMetrics;
use App\Services\BusinessHealthCheck\ComplianceDimensionCalculator;
use App\Services\BusinessHealthCheck\EfficiencyDimensionCalculator;
use App\Services\BusinessHealthCheck\HrDimensionCalculator;

uses()->group('business-health-check');

function bhcOps(array $o = [], array $snap = []): array
{
    return [new EfficiencyDimensionCalculator, bhcSnap($snap + ['operations' => new BhcOperationalMetrics(...$o)])];
}

function bhcEfficiency(string $code, array $o = [], array $snap = []): BhcIndicatorResult
{
    [$calc, $s] = bhcOps($o, $snap);

    return bhcIndicator($calc->calculate($s), $code);
}

function bhcHr(string $code, array $w = [], array $snap = []): BhcIndicatorResult
{
    $s = bhcSnap($snap + ['workforce' => new BhcWorkforceMetrics(...$w)]);

    return bhcIndicator((new HrDimensionCalculator)->calculate($s), $code);
}

function bhcCompliance(string $code, array $c = [], array $snap = []): BhcIndicatorResult
{
    $s = bhcSnap($snap + ['compliance' => new BhcComplianceMetrics(...$c)]);

    return bhcIndicator((new ComplianceDimensionCalculator)->calculate($s), $code);
}

it('EFI-01 menghitung DIO dari rata-rata persediaan, HPP, dan hari periode', function () {
    // 31 hari: 30000 x 31 / 40000 = 23.25 hari.
    $i = bhcEfficiency('EFI-01', ['averageInventoryValue' => '30000.00']);

    expect($i->rawValue)->toBe('23.25')->and($i->status)->toBe('very_healthy')->and($i->score)->toBe('100.00');
    expect(bhcEfficiency('EFI-01', ['averageInventoryValue' => '100000.00'])->status)->toBe('watch'); // 77.5 hari
    expect(bhcEfficiency('EFI-01', ['averageInventoryValue' => '200000.00'])->status)->toBe('critical'); // 155 hari
});

it('EFI-01 not_applicable untuk perusahaan jasa tanpa persediaan', function () {
    $i = bhcEfficiency('EFI-01', [], ['cogs' => '0.00']);

    expect($i->status)->toBe('not_applicable')->and($i->score)->toBeNull();
});

it('EFI-02 tidak memberi skor palsu pada perusahaan jasa murni dan tanpa penjualan', function () {
    expect(bhcEfficiency('EFI-02', [], ['cogs' => '0.00'])->status)->toBe('not_applicable');
    expect(bhcEfficiency('EFI-02', ['averageInventoryValue' => '5000.00'], ['revenue' => '0.00'])->status)->toBe('not_applicable');
    $i = bhcEfficiency('EFI-02');
    expect($i->rawValue)->toBe('40.00')->and($i->status)->toBe('very_healthy');
    expect(bhcEfficiency('EFI-02', [], ['cogs' => '80000.00'])->status)->toBe('needs_attention');
});

it('EFI-03 murni dari ketepatan PO->GR bila tanpa produksi dan not_applicable tanpa aktivitas', function () {
    expect(bhcEfficiency('EFI-03')->status)->toBe('not_applicable');

    $i = bhcEfficiency('EFI-03', ['purchaseOrdersDue' => 10, 'purchaseOrdersOnTime' => 9]);
    expect($i->rawValue)->toBe('90.00')->and($i->status)->toBe('healthy');

    $late = bhcEfficiency('EFI-03', ['purchaseOrdersDue' => 10, 'purchaseOrdersOnTime' => 9, 'productionOrderCount' => 2, 'productionCost' => '1000.00', 'productionVariance' => '300.00']);
    expect($late->status)->toBe('critical')->and($late->metadata['production_variance_pct'])->toBe('30.00');
});

it('EFI-04 tidak melebihi 100 persen dan not_applicable tanpa persediaan', function () {
    expect(bhcEfficiency('EFI-04')->status)->toBe('not_applicable');
    expect(bhcEfficiency('EFI-04', ['inventoryValue' => '1000.00', 'atRiskInventoryValue' => '4000.00'])->rawValue)->toBe('100.00');

    $i = bhcEfficiency('EFI-04', ['inventoryValue' => '100000.00', 'atRiskInventoryValue' => '1000.00']);
    expect($i->rawValue)->toBe('1.00')->and($i->status)->toBe('very_healthy');
});

it('EFI-05 memakai nilai absolut selisih opname dan penyesuaian terhadap rata-rata persediaan', function () {
    expect(bhcEfficiency('EFI-05')->status)->toBe('not_applicable');

    $i = bhcEfficiency('EFI-05', ['averageInventoryValue' => '100000.00', 'stocktakeVarianceValue' => '600.00', 'stockAdjustmentValue' => '400.00', 'stocktakeCount' => 1]);
    expect($i->rawValue)->toBe('1.00')->and($i->status)->toBe('healthy');
    expect(bhcEfficiency('EFI-05', ['averageInventoryValue' => '100000.00'])->metadata)->toHaveKey('no_stocktake_in_period');
});

it('D3 mengecualikan indikator tanpa data untuk perusahaan jasa dan tetap menilai indikator aktif', function () {
    $d = (new EfficiencyDimensionCalculator)->calculate(bhcSnap(['cogs' => '0.00', 'operations' => new BhcOperationalMetrics]));

    expect($d->key)->toBe('efficiency')->and($d->defaultWeightPct)->toBe('15.00')->and($d->score)->toBeNull();
    expect(array_map(fn ($i) => $i->status, $d->indicators))->each->toBe('not_applicable');
});

it('SDM-01 menilai rasio biaya tenaga kerja dan menangani pendapatan nol', function () {
    $i = bhcHr('SDM-01'); // payrollExpense 10000 / revenue 100000 = 10%
    expect($i->rawValue)->toBe('10.00')->and($i->status)->toBe('very_healthy');
    expect(bhcHr('SDM-01', [], ['revenue' => '0.00'])->status)->toBe('critical');
    expect(bhcHr('SDM-01', [], ['revenue' => '0.00', 'payrollExpense' => '0.00'])->status)->toBe('not_applicable');
    // Biaya PayrollRun dipakai bila jurnal belum ada.
    expect(bhcHr('SDM-01', ['payrollRunCost' => '30000.00'], ['payrollExpense' => '0.00'])->rawValue)->toBe('30.00');
});

it('SDM-02 menghitung pendapatan per karyawan dan trennya', function () {
    $i = bhcHr('SDM-02'); // 100000/10 = 10000 vs 80000/10 = 8000 -> +25%
    expect($i->rawValue)->toBe('10000.00')->and($i->status)->toBe('very_healthy')->and($i->metadata['growth_pct'])->toBe('25.00');
    expect(bhcHr('SDM-02', [], ['activeEmployees' => 0])->status)->toBe('not_applicable');
    expect(bhcHr('SDM-02', [], ['comparisonRevenue' => '200000.00'])->status)->toBe('critical');
    expect(bhcHr('SDM-02', [], ['hasComparison' => false])->status)->toBe('healthy');
});

it('SDM-03 menggabungkan kehadiran dan lembur dengan status terburuk', function () {
    expect(bhcHr('SDM-03')->status)->toBe('not_applicable');

    $ok = bhcHr('SDM-03', ['attendanceExpectedDays' => 100, 'attendanceAttendedDays' => 96, 'payrollBaseSalary' => '100000.00', 'payrollOvertimeAmount' => '10000.00']);
    expect($ok->status)->toBe('healthy')->and($ok->metadata['attendance_pct'])->toBe('96.00')->and($ok->metadata['overtime_pct'])->toBe('10.00');

    $badOvertime = bhcHr('SDM-03', ['attendanceExpectedDays' => 100, 'attendanceAttendedDays' => 99, 'payrollBaseSalary' => '100000.00', 'payrollOvertimeAmount' => '30000.00']);
    expect($badOvertime->status)->toBe('watch');
});

it('PAT-01 menilai dokumen pajak tertunggak dan ketepatan bayar tagihan', function () {
    expect(bhcCompliance('PAT-01')->status)->toBe('not_applicable');

    $clean = bhcCompliance('PAT-01', ['taxDocumentCount' => 5, 'billsDue' => 20, 'billsPaidOnTime' => 20]);
    expect($clean->status)->toBe('very_healthy')->and($clean->rawValue)->toBe('0');

    $late = bhcCompliance('PAT-01', ['taxDocumentCount' => 5, 'draftTaxInvoicesOverdue' => 1, 'unremittedWithholdingSlips' => 1, 'billsDue' => 10, 'billsPaidOnTime' => 10]);
    expect($late->status)->toBe('needs_attention');

    $bills = bhcCompliance('PAT-01', ['taxDocumentCount' => 5, 'billsDue' => 10, 'billsPaidOnTime' => 6]);
    expect($bills->status)->toBe('critical')->and($bills->metadata['bills_on_time_pct'])->toBe('60.00');
});

it('PAT-02 menilai keseimbangan buku besar, draft lampau, dan penutupan M-1', function () {
    $ok = bhcCompliance('PAT-02', ['priorJournalEntries' => 10]);
    expect($ok->status)->toBe('very_healthy');

    expect(bhcCompliance('PAT-02', ['trialBalanceDifference' => '-0.01', 'priorJournalEntries' => 10])->status)->toBe('critical');
    expect(bhcCompliance('PAT-02', ['priorDraftJournalEntries' => 2, 'priorJournalEntries' => 10])->status)->toBe('needs_attention');
    expect(bhcCompliance('PAT-02', ['priorDraftJournalEntries' => 2, 'priorJournalEntries' => 10], ['previousMonthClosed' => false])->status)->toBe('watch');
    // Tanpa jurnal lampau, M-1 yang belum ditutup tidak dihukum.
    expect(bhcCompliance('PAT-02', [], ['previousMonthClosed' => false])->status)->toBe('very_healthy');
    expect(bhcCompliance('PAT-02', [], ['hasLedgerData' => false])->status)->toBe('not_applicable');
});

it('PAT-03 menghitung cakupan rekonsiliasi kas dan bank', function () {
    expect(bhcCompliance('PAT-03', [], ['cashAccountsTotal' => 0, 'cashAccountsReconciled' => 0])->status)->toBe('not_applicable');
    expect(bhcCompliance('PAT-03')->status)->toBe('very_healthy');

    $half = bhcCompliance('PAT-03', [], ['cashAccountsTotal' => 4, 'cashAccountsReconciled' => 2]);
    expect($half->rawValue)->toBe('50.00')->and($half->status)->toBe('needs_attention');
});

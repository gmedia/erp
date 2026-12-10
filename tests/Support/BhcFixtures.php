<?php

use App\DTOs\BusinessHealthCheck\BhcDimensionResult;
use App\DTOs\BusinessHealthCheck\BhcIndicatorResult;
use App\DTOs\BusinessHealthCheck\BhcMetricSnapshot;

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

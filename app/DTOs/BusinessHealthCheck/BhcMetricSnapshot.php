<?php

declare(strict_types=1);

namespace App\DTOs\BusinessHealthCheck;

use Carbon\CarbonImmutable;

/**
 * Metrik agregat BHC (BHC-PR1, #1196). Semua nilai uang berupa string desimal skala 2
 * (BCMath, tanpa float) dalam IDR dasar, siap dipakai kalkulator dimensi BHC-PR2/PR3.
 */
final readonly class BhcMetricSnapshot
{
    public function __construct(
        public int $companyId,
        public ?int $branchId,
        public string $periodStart,
        public string $periodEnd,
        public bool $hasLedgerData,
        // Saldo kumulatif s.d. akhir periode.
        public string $cash,
        public string $currentAssets,
        public string $totalAssets,
        public string $openingTotalAssets,
        public string $averageTotalAssets,
        public string $currentLiabilities,
        public string $totalLiabilities,
        /** null pada laporan cabang: ekuitas dicatat di tingkat perusahaan (SOL-01 = DATA_TIDAK_TERSEDIA). */
        public ?string $equity,
        // Mutasi periode berjalan.
        public string $revenue,
        public string $cogs,
        public string $operatingExpense,
        public string $depreciationExpense,
        public string $payrollExpense,
        public string $netIncome,
        public string $cashInflow,
        public string $cashOutflow,
        // Mutasi periode pembanding.
        public bool $hasComparison,
        public string $comparisonRevenue,
        public string $comparisonCogs,
        public string $comparisonNetIncome,
        public string $comparisonNetCashFlow,
        // Arus kas keluar 90 hari terakhir.
        public string $cashOutflow90Days,
        public string $averageDailyCashOutflow,
        // Subledger (IDR dasar) dan data pendukung.
        public string $receivablesTotal,
        public string $receivablesOverdue30,
        public string $payablesTotal,
        public string $payablesOverdue30,
        public int $activeEmployees,
        public bool $previousMonthClosed,
        public int $cashAccountsTotal,
        public int $cashAccountsReconciled,
        // Tambahan BHC-PR2 (aditif): aset tetap in-service (IDR dasar) dan target pendapatan Budget aktif.
        public string $fixedAssetsGrossCost = '0.00',
        public string $fixedAssetsNetBookValue = '0.00',
        /** null bila tidak ada Budget aktif (approved/locked) pada periode, atau pada laporan cabang. */
        public ?string $budgetRevenueTarget = null,
        // Tambahan BHC-PR3 (aditif): metrik operasional D3, SDM D5, dan kepatuhan D6.
        public BhcOperationalMetrics $operations = new BhcOperationalMetrics,
        public BhcWorkforceMetrics $workforce = new BhcWorkforceMetrics,
        public BhcComplianceMetrics $compliance = new BhcComplianceMetrics,
    ) {}

    public function operatingIncome(): string
    {
        return bcsub($this->grossProfit(), $this->operatingExpense, 2);
    }

    /** Jumlah hari periode analisis (inklusif), minimal 1. */
    public function periodDays(): int
    {
        $diff = CarbonImmutable::parse($this->periodStart)->startOfDay()->diff(CarbonImmutable::parse($this->periodEnd)->startOfDay());

        return $diff->invert === 1 ? 1 : ((int) $diff->days + 1);
    }

    public function netCashFlow(): string
    {
        return bcsub($this->cashInflow, $this->cashOutflow, 2);
    }

    public function grossProfit(): string
    {
        return bcsub($this->revenue, $this->cogs, 2);
    }

    public function isConsolidated(): bool
    {
        return $this->branchId === null;
    }
}

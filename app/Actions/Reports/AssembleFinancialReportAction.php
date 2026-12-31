<?php

declare(strict_types=1);

namespace App\Actions\Reports;

use App\Actions\ReportConfigurations\GetReportConfigurationByTypeAction;
use App\DTOs\Reports\FinancialReportFilters;
use App\Models\ReportConfiguration;
use App\Services\Accounting\Psak118IncomeStatementBuilder;
use App\Services\FinancialReportService;

/**
 * Isi laporan keuangan yang dipakai bersama oleh halaman (JSON) dan PDF, supaya angka keduanya selalu sama.
 *
 * Tanpa filter (belum ada tahun fiskal) hasilnya laporan kosong dengan konfigurasi tetap terisi.
 */
final class AssembleFinancialReportAction
{
    public function __construct(
        private readonly FinancialReportService $reports,
        private readonly Psak118IncomeStatementBuilder $psak118,
        private readonly GetReportConfigurationByTypeAction $configurations,
        private readonly EvaluateReportSectionsAction $evaluateSections,
    ) {}

    /**
     * @return array{report: array<int, array<string, mixed>>, configuration: array<string, mixed>|null, computed_sections: array<int, array<string, mixed>>}
     */
    public function trialBalance(?FinancialReportFilters $filters): array
    {
        $report = $filters
            ? $this->reports->getTrialBalance($filters->fiscalYearId, $filters->branchId, $filters->companyId)
            : [];
        $totals = $this->reports->sumTrialBalanceTotals($report);

        // Section tanpa filter akun membaca total berdasarkan kode section
        // (lihat ReportConfigurationSeeder::seedTrialBalance).
        return $this->withSections(ReportConfiguration::TYPE_TRIAL_BALANCE, $report, $filters ? [
            'all_accounts' => $totals['total_debit'],
            'total_debit_credit' => $totals['total_debit'],
        ] : null);
    }

    /**
     * @return array{report: array<string, mixed>, configuration: array<string, mixed>|null, computed_sections: array<int, array<string, mixed>>}
     */
    public function balanceSheet(?FinancialReportFilters $filters): array
    {
        $report = $filters ? $this->reports->getBalanceSheet(
            $filters->fiscalYearId,
            $filters->comparisonYearId,
            $filters->branchId,
            $filters->companyId,
        ) : [];

        return $this->withSections(ReportConfiguration::TYPE_BALANCE_SHEET, $report, $filters ? $report['totals'] ?? [] : null);
    }

    /**
     * Bagian konfigurasi menghitung total format standar, jadi tidak dipakai di format PSAK 118.
     *
     * @return array{report: array<string, mixed>, configuration: array<string, mixed>|null, computed_sections: array<int, array<string, mixed>>}
     */
    public function incomeStatement(?FinancialReportFilters $filters, bool $isPsak118 = false): array
    {
        $arguments = $filters ? [
            $filters->fiscalYearId,
            $filters->comparisonYearId,
            $filters->branchId,
            $filters->departmentId,
            $filters->withoutDepartment,
            $filters->companyId,
        ] : null;

        if ($isPsak118) {
            return [
                'report' => $arguments ? $this->psak118->build(...$arguments) : [],
                'configuration' => null,
                'computed_sections' => [],
            ];
        }

        $report = $arguments ? $this->reports->getIncomeStatement(...$arguments) : [];

        return $this->withSections(ReportConfiguration::TYPE_INCOME_STATEMENT, $report, $arguments ? $report['totals'] ?? [] : null);
    }

    /**
     * @return array{
     *     report: array<int, array<string, mixed>>,
     *     configuration: array<string, mixed>|null,
     *     computed_sections: array<int, array<string, mixed>>,
     *     activities: array{operating: float, investing: float, financing: float},
     *     opening_cash_balance: float,
     *     net_change: float,
     *     closing_cash_balance: float,
     * }
     */
    public function cashFlow(?FinancialReportFilters $filters): array
    {
        $report = [];
        $totals = null;
        $openingCash = 0.0;

        if ($filters) {
            $report = $this->reports->getCashFlow($filters->fiscalYearId, $filters->branchId, $filters->companyId);
            $openingCash = $this->reports->getOpeningCashBalance($filters->fiscalYearId, $filters->branchId, $filters->companyId);
            // Reuse the rows already fetched above instead of re-running the
            // cash-flow account query inside getCashFlowTotals().
            $totals = $this->reports->getCashFlowTotals($filters->fiscalYearId, $filters->branchId, $report, $filters->companyId);
        }

        $netChange = $totals['net_change'] ?? 0.0;

        return [
            ...$this->withSections(ReportConfiguration::TYPE_CASH_FLOW, $report, $totals),
            'activities' => [
                'operating' => $totals['operating_cash_flow'] ?? 0.0,
                'investing' => $totals['investing_cash_flow'] ?? 0.0,
                'financing' => $totals['financing_cash_flow'] ?? 0.0,
            ],
            'opening_cash_balance' => $openingCash,
            'net_change' => $netChange,
            'closing_cash_balance' => round($openingCash + $netChange, 2),
        ];
    }

    /**
     * @return array{report: array<string, mixed>}
     */
    public function comparative(?FinancialReportFilters $filters): array
    {
        return ['report' => $filters ? $this->reports->getComparativeReport(
            $filters->fiscalYearId,
            $filters->comparisonYearId,
            $filters->branchId,
            $filters->companyId,
        ) : []];
    }

    /**
     * @template TReport of array
     *
     * @param  TReport  $report
     * @param  array<string, float|int>|null  $totals  null = tanpa tahun fiskal, bagian tidak dihitung
     * @return array{report: TReport, configuration: array<string, mixed>|null, computed_sections: array<int, array<string, mixed>>}
     */
    private function withSections(string $type, array $report, ?array $totals): array
    {
        // Resolve once per request: reused for computed sections and response.
        $configuration = $this->configurations->execute($type);

        return [
            'report' => $report,
            'configuration' => $configuration,
            'computed_sections' => $configuration !== null && $totals !== null
                ? $this->evaluateSections->execute($configuration['sections'], $totals)
                : [],
        ];
    }
}

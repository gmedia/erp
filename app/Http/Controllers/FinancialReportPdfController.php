<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Reports\AssembleFinancialReportAction;
use App\Actions\Reports\ExportFinancialReportPdfAction;
use App\Actions\Reports\GetProfitLossByDepartmentAction;
use App\DTOs\Reports\FinancialReportFilters;
use App\Http\Controllers\Concerns\InteractsWithFinancialReportRequest;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\RespondsWithDocumentPdf;
use App\Http\Requests\Reports\BalanceSheetReportRequest;
use App\Http\Requests\Reports\CashFlowReportRequest;
use App\Http\Requests\Reports\ComparativeReportRequest;
use App\Http\Requests\Reports\IncomeStatementReportRequest;
use App\Http\Requests\Reports\ProfitLossByDepartmentReportRequest;
use App\Http\Requests\Reports\TrialBalanceFinancialReportRequest;
use App\Services\Pdf\FinancialReportPdfMapper;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Response;

/**
 * Unduhan PDF laporan keuangan (#2264). Angkanya dari perakitan yang sama dengan endpoint JSON di
 * {@see ReportController}.
 */
class FinancialReportPdfController extends Controller
{
    use InteractsWithFinancialReportRequest;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;
    use RespondsWithDocumentPdf;

    public function __construct(
        private readonly AssembleFinancialReportAction $reports,
        private readonly ExportFinancialReportPdfAction $pdf,
    ) {}

    public function trialBalance(TrialBalanceFinancialReportRequest $request): Response
    {
        $filters = $this->scopedFilters($request);

        return $this->download($request, FinancialReportPdfMapper::TRIAL_BALANCE, $filters, $this->reports->trialBalance($filters));
    }

    public function balanceSheet(BalanceSheetReportRequest $request): Response
    {
        $filters = $this->scopedFilters($request);

        return $this->download($request, FinancialReportPdfMapper::BALANCE_SHEET, $filters, $this->reports->balanceSheet($filters));
    }

    public function incomeStatement(IncomeStatementReportRequest $request): Response
    {
        $filters = $this->scopedFilters($request);
        $isPsak118 = $this->isPsak118($request);

        return $this->download(
            $request,
            $isPsak118 ? FinancialReportPdfMapper::INCOME_STATEMENT_PSAK118 : FinancialReportPdfMapper::INCOME_STATEMENT,
            $filters,
            $this->reports->incomeStatement($filters, $isPsak118),
        );
    }

    public function cashFlow(CashFlowReportRequest $request): Response
    {
        $filters = $this->scopedFilters($request);

        return $this->download($request, FinancialReportPdfMapper::CASH_FLOW, $filters, $this->reports->cashFlow($filters));
    }

    public function comparative(ComparativeReportRequest $request): Response
    {
        $filters = $this->scopedFilters($request, usePreviousComparisonDefault: true);

        return $this->download($request, FinancialReportPdfMapper::COMPARATIVE, $filters, $this->reports->comparative($filters));
    }

    public function profitLossByDepartment(
        ProfitLossByDepartmentReportRequest $request,
        GetProfitLossByDepartmentAction $action,
    ): Response {
        $filters = $this->scopedFilters($request);

        return $this->download($request, FinancialReportPdfMapper::PROFIT_LOSS_BY_DEPARTMENT, $filters, [
            'report' => $action->execute($request, $filters->companyId),
        ]);
    }

    /**
     * Pengguna yang terikat satu cabang selalu mendapat cabangnya sendiri; cabang itu tercetak di PDF.
     */
    private function scopedFilters(FormRequest $request, bool $usePreviousComparisonDefault = false): FinancialReportFilters
    {
        $request->merge(['branch_id' => $this->resolveBranchFromRequest($request)]);
        ['selectedYearId' => $yearId, 'comparisonYearId' => $comparisonYearId] = $this->resolveFiscalYearContext(
            $request,
            withComparison: true,
            usePreviousComparisonDefault: $usePreviousComparisonDefault,
        );

        return $this->financialReportFilters($request, $yearId, $comparisonYearId) ?? abort(422);
    }

    /**
     * @param  'trial-balance'|'balance-sheet'|'income-statement'|'income-statement-psak118'|'cash-flow'|'comparative'|'profit-loss-by-department'  $report
     * @param  array<string, mixed>  $data
     */
    private function download(FormRequest $request, string $report, FinancialReportFilters $filters, array $data): Response
    {
        return $this->documentPdfResponse($request, $this->pdf->execute($report, $filters, $data));
    }
}

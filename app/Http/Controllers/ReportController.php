<?php

namespace App\Http\Controllers;

use App\Actions\Reports\AssembleFinancialReportAction;
use App\Actions\Reports\ExportBalanceSheetReportAction;
use App\Actions\Reports\ExportCashFlowReportAction;
use App\Actions\Reports\ExportComparativeReportAction;
use App\Actions\Reports\ExportIncomeStatementReportAction;
use App\Actions\Reports\ExportProfitLossByDepartmentReportAction;
use App\Actions\Reports\ExportTrialBalanceFinancialReportAction;
use App\Actions\Reports\GetProfitLossByDepartmentAction;
use App\Http\Controllers\Concerns\InteractsWithFinancialReportRequest;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Reports\BalanceSheetReportRequest;
use App\Http\Requests\Reports\CashFlowReportRequest;
use App\Http\Requests\Reports\ComparativeReportRequest;
use App\Http\Requests\Reports\IncomeStatementReportRequest;
use App\Http\Requests\Reports\ProfitLossByDepartmentReportRequest;
use App\Http\Requests\Reports\TrialBalanceFinancialReportRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    use InteractsWithFinancialReportRequest;
    use ResolvesCompanyScope;

    public function __construct(
        protected AssembleFinancialReportAction $reports,
    ) {}

    public function trialBalance(Request $request): JsonResponse
    {
        [
            'fiscalYears' => $fiscalYears,
            'selectedYearId' => $selectedYearId,
        ] = $this->resolveFiscalYearContext($request);

        return response()->json([
            'fiscalYears' => $fiscalYears,
            'selectedYearId' => (int) $selectedYearId,
            ...$this->reports->trialBalance($this->financialReportFilters($request, $selectedYearId)),
        ]);
    }

    public function balanceSheet(Request $request): JsonResponse
    {
        [
            'fiscalYears' => $fiscalYears,
            'selectedYearId' => $selectedYearId,
            'comparisonYearId' => $comparisonYearId,
        ] = $this->resolveFiscalYearContext($request, withComparison: true);

        return response()->json([
            'fiscalYears' => $fiscalYears,
            'selectedYearId' => (int) $selectedYearId,
            'comparisonYearId' => $comparisonYearId ? (int) $comparisonYearId : null,
            ...$this->reports->balanceSheet($this->financialReportFilters($request, $selectedYearId, $comparisonYearId)),
        ]);
    }

    public function incomeStatement(Request $request): JsonResponse
    {
        $request->validate([
            'department_id' => IncomeStatementReportRequest::departmentIdRules(),
            'presentation' => IncomeStatementReportRequest::presentationRules(),
        ]);

        [
            'fiscalYears' => $fiscalYears,
            'selectedYearId' => $selectedYearId,
            'comparisonYearId' => $comparisonYearId,
        ] = $this->resolveFiscalYearContext($request, withComparison: true);

        return response()->json([
            'fiscalYears' => $fiscalYears,
            'selectedYearId' => (int) $selectedYearId,
            'comparisonYearId' => $comparisonYearId ? (int) $comparisonYearId : null,
            ...$this->reports->incomeStatement(
                $this->financialReportFilters($request, $selectedYearId, $comparisonYearId),
                $this->isPsak118($request),
            ),
        ]);
    }

    public function profitLossByDepartment(Request $request, GetProfitLossByDepartmentAction $action): JsonResponse
    {
        [
            'fiscalYears' => $fiscalYears,
            'selectedYearId' => $selectedYearId,
        ] = $this->resolveFiscalYearContext($request);

        $report = [];

        if ($selectedYearId) {
            $reportRequest = ProfitLossByDepartmentReportRequest::createFrom($request);
            $reportRequest->merge(['fiscal_year_id' => $selectedYearId]);
            $report = $action->execute($reportRequest, $this->activeCompanyId($request));
        }

        return response()->json([
            'fiscalYears' => $fiscalYears,
            'selectedYearId' => (int) $selectedYearId,
            'report' => $report,
        ]);
    }

    public function exportProfitLossByDepartment(
        ProfitLossByDepartmentReportRequest $request,
        ExportProfitLossByDepartmentReportAction $action,
    ): JsonResponse {
        return $action->execute([...$request->validated(), 'company_id' => $this->activeCompanyId($request)]);
    }

    public function cashFlow(Request $request): JsonResponse
    {
        [
            'fiscalYears' => $fiscalYears,
            'selectedYearId' => $selectedYearId,
        ] = $this->resolveFiscalYearContext($request);

        return response()->json([
            'fiscalYears' => $fiscalYears,
            'selectedYearId' => (int) $selectedYearId,
            ...$this->reports->cashFlow($this->financialReportFilters($request, $selectedYearId)),
        ]);
    }

    public function comparative(Request $request): JsonResponse
    {
        [
            'fiscalYears' => $fiscalYears,
            'selectedYearId' => $selectedYearId,
            'comparisonYearId' => $comparisonYearId,
        ] = $this->resolveFiscalYearContext(
            $request,
            withComparison: true,
            usePreviousComparisonDefault: true,
        );

        return response()->json([
            'fiscalYears' => $fiscalYears,
            'selectedYearId' => $selectedYearId,
            'comparisonYearId' => $comparisonYearId,
            ...$this->reports->comparative($this->financialReportFilters($request, $selectedYearId, $comparisonYearId)),
        ]);
    }

    public function exportTrialBalance(
        TrialBalanceFinancialReportRequest $request,
        ExportTrialBalanceFinancialReportAction $action,
    ): JsonResponse {
        return $action->execute([...$request->validated(), 'company_id' => $this->activeCompanyId($request)]);
    }

    public function exportBalanceSheet(
        BalanceSheetReportRequest $request,
        ExportBalanceSheetReportAction $action,
    ): JsonResponse {
        return $action->execute([...$request->validated(), 'company_id' => $this->activeCompanyId($request)]);
    }

    public function exportIncomeStatement(
        IncomeStatementReportRequest $request,
        ExportIncomeStatementReportAction $action,
    ): JsonResponse {
        return $action->execute([...$request->validated(), 'company_id' => $this->activeCompanyId($request)]);
    }

    public function exportCashFlow(CashFlowReportRequest $request, ExportCashFlowReportAction $action): JsonResponse
    {
        return $action->execute([...$request->validated(), 'company_id' => $this->activeCompanyId($request)]);
    }

    public function exportComparative(
        ComparativeReportRequest $request,
        ExportComparativeReportAction $action,
    ): JsonResponse {
        return $action->execute([...$request->validated(), 'company_id' => $this->activeCompanyId($request)]);
    }
}

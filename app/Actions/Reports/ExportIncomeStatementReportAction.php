<?php

namespace App\Actions\Reports;

use App\Actions\Concerns\ExportsReportToExcel;
use App\Exports\IncomeStatementReportExport;
use App\Exports\Psak118IncomeStatementReportExport;
use App\Http\Requests\Reports\IncomeStatementReportRequest;

class ExportIncomeStatementReportAction
{
    use ExportsReportToExcel;

    protected function filenamePrefix(): string
    {
        return 'income_statement_report';
    }

    protected function makeExport(array $filters): object
    {
        return ($filters['presentation'] ?? null) === IncomeStatementReportRequest::PRESENTATION_PSAK118
            ? new Psak118IncomeStatementReportExport($filters)
            : new IncomeStatementReportExport($filters);
    }
}

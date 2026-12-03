<?php

namespace App\Actions\Reports;

use App\Actions\Concerns\ExportsReportToExcel;
use App\Exports\ProfitLossByDepartmentReportExport;

class ExportProfitLossByDepartmentReportAction
{
    use ExportsReportToExcel;

    protected function filenamePrefix(): string
    {
        return 'profit_loss_by_department_report';
    }

    protected function makeExport(array $filters): object
    {
        return new ProfitLossByDepartmentReportExport($filters);
    }
}

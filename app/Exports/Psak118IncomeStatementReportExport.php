<?php

namespace App\Exports;

use App\Exports\Concerns\AbstractFinancialReportExport;
use App\Services\Accounting\Psak118IncomeStatementBuilder;
use Illuminate\Support\Collection;

class Psak118IncomeStatementReportExport extends AbstractFinancialReportExport
{
    public function collection(): Collection
    {
        $report = app(Psak118IncomeStatementBuilder::class)->build(
            $this->resolveFiscalYearId(),
            $this->resolveComparisonYearId(),
            $this->resolveBranchId(),
            $this->resolveDepartmentId(),
            withoutDepartment: $this->resolveWithoutDepartment(),
            companyId: $this->resolveCompanyId(),
        );

        $rows = [];

        foreach ($report['sections'] as ['category' => $category, 'subtotal' => $subtotal, 'accounts' => $accounts]) {
            $categoryLabel = __("psak118.category.{$category}");
            $subtotalLabel = __("psak118.subtotal.{$subtotal}");

            $rows = [
                ...$rows,
                ...$this->flattenTree($accounts, $categoryLabel),
                $this->summaryRow($categoryLabel, "Total {$categoryLabel}", $report['totals'], $category),
                $this->summaryRow($subtotalLabel, $subtotalLabel, $report['totals'], $subtotal),
            ];
        }

        return collect($rows);
    }
}

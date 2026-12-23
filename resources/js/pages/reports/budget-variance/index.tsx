'use client';

import {
    createEmptyReportFilters,
    createReportBreadcrumbs,
    ReportDataTablePage,
} from '@/components/common/ReportDataTablePage';
import { budgetVarianceColumns } from '@/components/reports/budget-variance/Columns';
import { createBudgetVarianceFilterFields } from '@/components/reports/budget-variance/Filters';
import { useActiveCompanyId } from '@/hooks/useActiveCompanyId';
import { type BudgetVarianceItem } from '@/types/budget';

export default function BudgetVarianceReportPage() {
    const activeCompanyId = useActiveCompanyId();

    return (
        <ReportDataTablePage<BudgetVarianceItem>
            // Anggaran terpilih milik perusahaan sebelumnya: mulai ulang dengan anggaran bawaan perusahaan baru.
            key={activeCompanyId}
            title="Budget Variance Report"
            titleKey="page.budget_variance.title"
            descriptionKey="page.budget_variance.description"
            breadcrumbs={createReportBreadcrumbs(
                'Budget Variance',
                '/reports/budget-variance',
                'menu.budget_variance_report',
            )}
            columns={budgetVarianceColumns}
            filterFields={createBudgetVarianceFilterFields()}
            initialFilters={createEmptyReportFilters([
                'budget_id',
                'status',
                'account_type',
            ] as const)}
            endpoint="/api/reports/budget-variance"
            queryKey={['budget-variance-report']}
            entityName="Budget Variance"
            exportEndpoint="/api/reports/budget-variance/export"
            requiredFilters={['budget_id']}
            requiredFilterHintKey="reports.selectFilterBudget"
            defaultFilterKeys={['budget_id']}
            summaryMobileOnly
            summaryColumns={[
                {
                    key: 'total_allocated',
                    label: 'Allocated',
                    columnId: 'allocated',
                },
                { key: 'total_actual', label: 'Actual', columnId: 'actual' },
                {
                    key: 'total_available',
                    label: 'Available',
                    columnId: 'available',
                },
                {
                    key: 'overall_variance_percent',
                    label: 'Variance %',
                    columnId: 'variance_percent',
                    format: 'percent',
                },
            ]}
        />
    );
}

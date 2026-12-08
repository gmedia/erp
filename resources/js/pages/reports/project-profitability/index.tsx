'use client';

import {
    createReportBreadcrumbs,
    ReportDataTablePage,
} from '@/components/common/ReportDataTablePage';
import { projectProfitabilityColumns } from '@/components/reports/project-profitability/Columns';
import { ExportCsvButton } from '@/components/reports/project-profitability/ExportCsvButton';
import { createProjectProfitabilityFilterFields } from '@/components/reports/project-profitability/Filters';
import { ProfitabilityKpis } from '@/components/reports/project-profitability/ProfitabilityKpis';
import type {
    ProjectProfitabilityRow,
    ProjectProfitabilityTotals,
} from '@/components/reports/project-profitability/types';

const EXPORT_ENDPOINT = '/api/reports/project-profitability/export';

export default function ProjectProfitabilityReport() {
    return (
        <ReportDataTablePage<ProjectProfitabilityRow>
            title="Project Profitability"
            titleKey="page.project_profitability.title"
            descriptionKey="page.project_profitability.description"
            breadcrumbs={createReportBreadcrumbs(
                'Project Profitability',
                '/reports/project-profitability',
                'menu.project_profitability',
            )}
            columns={projectProfitabilityColumns}
            filterFields={createProjectProfitabilityFilterFields()}
            initialFilters={{
                search: '',
                branch_id: '',
                status: '',
                customer_id: '',
                date_from: '',
                date_to: '',
            }}
            endpoint="/api/reports/project-profitability"
            queryKey={['project-profitability-report']}
            entityName="Project Profitability"
            exportEndpoint={EXPORT_ENDPOINT}
            mobileLayout="table"
            defaultColumnVisibility={{
                customer: false,
                budget_utilization_percent: false,
            }}
            renderSummary={(summary, { isLoading }) => (
                <ProfitabilityKpis
                    isLoading={isLoading}
                    totals={
                        summary?.totals as
                            | ProjectProfitabilityTotals
                            | undefined
                    }
                />
            )}
            renderToolbarActions={(filters) => (
                <ExportCsvButton endpoint={EXPORT_ENDPOINT} filters={filters} />
            )}
        />
    );
}

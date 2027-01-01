'use client';

import {
    createReportBreadcrumbs,
    ReportDataTablePage,
} from '@/components/common/ReportDataTablePage';
import {
    demandForecastReportColumns,
    type DemandForecastReportItem,
} from '@/components/reports/demand-forecast/Columns';
import { DemandForecastExportButton } from '@/components/reports/demand-forecast/ExportButton';
import { createDemandForecastReportFilterFields } from '@/components/reports/demand-forecast/Filters';
import { DemandForecastSummaryCards } from '@/components/reports/demand-forecast/SummaryCards';

export default function DemandForecastReportPage() {
    return (
        <ReportDataTablePage<DemandForecastReportItem>
            title="Demand Forecast Report"
            titleKey="page.demand_forecast.title"
            descriptionKey="page.demand_forecast.description"
            breadcrumbs={createReportBreadcrumbs(
                'Demand Forecast',
                '/reports/demand-forecast',
                'menu.demand_forecast',
            )}
            columns={demandForecastReportColumns}
            filterFields={createDemandForecastReportFilterFields()}
            initialFilters={{
                search: '',
                warehouse_id: '',
                branch_id: '',
                product_category_id: '',
                horizon_days: '30',
                lookback_days: '90',
                only_reorder: '',
            }}
            endpoint="/api/reports/demand-forecast"
            queryKey={['demand-forecast-report']}
            entityName="Demand Forecast Report"
            exportEndpoint=""
            defaultColumnVisibility={{ seasonal_index: false }}
            renderSummary={(summary, { isLoading }) => (
                <DemandForecastSummaryCards
                    summary={summary}
                    isLoading={isLoading}
                />
            )}
            renderToolbarActions={(filters) => (
                <DemandForecastExportButton filters={filters} />
            )}
        />
    );
}

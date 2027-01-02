'use client';

import {
    createReportBreadcrumbs,
    ReportDataTablePage,
} from '@/components/common/ReportDataTablePage';
import {
    createDemandForecastReportColumns,
    type DemandForecastReportItem,
} from '@/components/reports/demand-forecast/Columns';
import {
    CreateReplenishmentDialog,
    type DemandForecastReplenishmentResult,
} from '@/components/reports/demand-forecast/CreateReplenishmentDialog';
import { DemandForecastExportButton } from '@/components/reports/demand-forecast/ExportButton';
import { createDemandForecastReportFilterFields } from '@/components/reports/demand-forecast/Filters';
import { DemandForecastSummaryCards } from '@/components/reports/demand-forecast/SummaryCards';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { useQueryClient } from '@tanstack/react-query';
import type { Row, RowSelectionState } from '@tanstack/react-table';
import { FilePlus2 } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { toast } from 'sonner';

export default function DemandForecastReportPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const canCreatePurchaseRequest = can('purchase_request.create');
    const canCreatePurchaseRfq = can('purchase_rfq.create');
    const canCreateReplenishment =
        canCreatePurchaseRequest || canCreatePurchaseRfq;
    const [rowSelection, setRowSelection] = useState<RowSelectionState>({});
    const [replenishmentRows, setReplenishmentRows] = useState<
        DemandForecastReportItem[] | null
    >(null);

    const columns = useMemo(
        () =>
            createDemandForecastReportColumns({
                withSelection: canCreateReplenishment,
            }),
        [canCreateReplenishment],
    );

    const getRowId = useCallback(
        (row: DemandForecastReportItem) =>
            `${row.warehouse.id}:${row.product.id}`,
        [],
    );

    const enableRowSelection = useCallback(
        (row: Row<DemandForecastReportItem>) =>
            Number.parseFloat(row.original.suggested_reorder_qty) > 0,
        [],
    );

    const handleReplenishmentSuccess = useCallback(
        (result: DemandForecastReplenishmentResult) => {
            setReplenishmentRows(null);
            setRowSelection({});
            void queryClient.invalidateQueries({
                queryKey: ['purchase-requests'],
            });
            void queryClient.invalidateQueries({ queryKey: ['purchase-rfqs'] });

            const document = result.document;

            if (document === null) {
                return;
            }

            const number = document.number ?? document.ulid;
            const url =
                document.type === 'purchase_rfq'
                    ? `/purchase-rfqs/${document.ulid}`
                    : `/purchase-requests?search=${encodeURIComponent(number)}&document_ulid=${encodeURIComponent(document.ulid)}`;

            toast.success(
                t(
                    result.idempotent_replay
                        ? 'demand_forecast.replenishment.created_replay'
                        : 'demand_forecast.replenishment.created',
                    { number },
                ),
                {
                    description: (
                        <Link
                            to={url}
                            className="font-medium underline underline-offset-2"
                            data-testid="replenishment-draft-link"
                        >
                            {number}
                        </Link>
                    ),
                    action: {
                        label: t('demand_forecast.replenishment.view_draft'),
                        onClick: () => {
                            void navigate(url);
                        },
                    },
                },
            );
        },
        [navigate, queryClient, t],
    );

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
            columns={columns}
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
            rowSelection={canCreateReplenishment ? rowSelection : undefined}
            onRowSelectionChange={
                canCreateReplenishment ? setRowSelection : undefined
            }
            getRowId={canCreateReplenishment ? getRowId : undefined}
            enableRowSelection={
                canCreateReplenishment ? enableRowSelection : undefined
            }
            renderSummary={(summary, { isLoading }) => (
                <DemandForecastSummaryCards
                    summary={summary}
                    isLoading={isLoading}
                />
            )}
            renderToolbarActions={(filters, { selectedRows }) => (
                <>
                    {canCreateReplenishment ? (
                        <Button
                            type="button"
                            size="sm"
                            className="max-md:h-11 max-md:min-w-11"
                            disabled={selectedRows.length === 0}
                            title={
                                selectedRows.length === 0
                                    ? t(
                                          'demand_forecast.replenishment.select_rows_hint',
                                      )
                                    : undefined
                            }
                            aria-label={t(
                                'demand_forecast.replenishment.button',
                            )}
                            data-testid="demand-forecast-create-replenishment"
                            onClick={() => setReplenishmentRows(selectedRows)}
                        >
                            <FilePlus2 className="h-4 w-4 sm:mr-2" />
                            <span className="hidden sm:inline">
                                {t('demand_forecast.replenishment.button')}
                            </span>
                        </Button>
                    ) : null}
                    <DemandForecastExportButton filters={filters} />
                </>
            )}
        >
            {replenishmentRows !== null ? (
                <CreateReplenishmentDialog
                    selectedRows={replenishmentRows}
                    canCreatePurchaseRequest={canCreatePurchaseRequest}
                    canCreatePurchaseRfq={canCreatePurchaseRfq}
                    onClose={() => setReplenishmentRows(null)}
                    onSuccess={handleReplenishmentSuccess}
                />
            ) : null}
        </ReportDataTablePage>
    );
}

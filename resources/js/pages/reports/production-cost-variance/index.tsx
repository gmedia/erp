'use client';

import { KpiCard } from '@/components/common/KpiCard';
import { PageHeader } from '@/components/common/PageHeader';
import { useListTable } from '@/components/common/list-table';
import { ManufacturingDataTable } from '@/components/manufacturing/ManufacturingDataTable';
import { ManufacturingReportFilterBar } from '@/components/manufacturing/ManufacturingFilterBar';
import { currentMonthRange } from '@/components/manufacturing/date-range';
import {
    ManufacturingEmptyState,
    ManufacturingErrorAlert,
    ManufacturingStatusBadge,
} from '@/components/manufacturing/manufacturing-ui';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import type {
    ProductionCostVarianceResult,
    ProductionCostVarianceRow,
} from '@/types/manufacturing-advanced';
import {
    formatCurrencyByRegionalSettings,
    formatNumberByRegionalSettings,
} from '@/utils/number-format';
import { useQuery } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import {
    AlertTriangle,
    BadgeDollarSign,
    ChartNoAxesCombined,
    ClipboardList,
    Scale,
    TrendingDown,
    TrendingUp,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';

function money(value: string | number): string {
    return formatCurrencyByRegionalSettings(value);
}

function quantity(value: string | number): string {
    return formatNumberByRegionalSettings(value, {
        maximumFractionDigits: 4,
    });
}

function CostBreakdown({
    material,
    labor,
    overhead,
    total,
}: Readonly<{
    material: string;
    labor: string;
    overhead: string;
    total: string;
}>) {
    return (
        <div className="space-y-0.5 text-right text-xs tabular-nums">
            <div className="text-muted-foreground">{money(material)}</div>
            <div className="text-muted-foreground">{money(labor)}</div>
            <div className="text-muted-foreground">{money(overhead)}</div>
            <div className="font-medium text-foreground">{money(total)}</div>
        </div>
    );
}

export default function ProductionCostVarianceReportPage() {
    const { t } = useTranslation();
    const initialRange = useMemo(currentMonthRange, []);
    const table = useListTable(15);

    const [startDate, setStartDate] = useState(initialRange.start);
    const [endDate, setEndDate] = useState(initialRange.end);
    const [branchId, setBranchId] = useState('');

    const query = useQuery({
        queryKey: ['production-cost-variance', startDate, endDate, branchId],
        queryFn: async () => {
            const { data } = await axios.get<{
                data: ProductionCostVarianceResult;
            }>('/api/manufacturing/production-cost-variance', {
                params: {
                    start_date: startDate,
                    end_date: endDate,
                    branch_id: branchId === '' ? undefined : branchId,
                },
            });

            return data.data;
        },
        enabled: startDate !== '' && endDate !== '',
    });

    const rows = query.data?.production_orders ?? [];
    const totalRows = rows.length;
    const perPage = table.perPage;
    const lastPage = Math.max(1, Math.ceil(totalRows / perPage));
    const currentPage = Math.min(table.page, lastPage);
    const from = totalRows === 0 ? 0 : (currentPage - 1) * perPage + 1;
    const to = Math.min(currentPage * perPage, totalRows);
    const pagedRows = rows.slice(from === 0 ? 0 : from - 1, to);

    const summary = query.data?.summary;

    const columns = useMemo<ColumnDef<ProductionCostVarianceRow>[]>(
        () => [
            {
                id: 'order',
                header: t('page.production_cost_variance.order_number'),
                meta: {
                    headerLabel: t(
                        'page.production_cost_variance.order_number',
                    ),
                    identity: true,
                },
                cell: ({ row }) => (
                    <div className="min-w-0">
                        <div className="font-medium text-foreground">
                            {row.original.order_number}
                        </div>
                        <div className="max-w-56 truncate text-xs text-muted-foreground">
                            {row.original.product_code} —{' '}
                            {row.original.product_name}
                        </div>
                    </div>
                ),
            },
            {
                id: 'status',
                header: t('page.production_cost_variance.status'),
                meta: {
                    headerLabel: t('page.production_cost_variance.status'),
                },
                cell: ({ row }) => (
                    <ManufacturingStatusBadge status={row.original.status} />
                ),
            },
            {
                id: 'quantities',
                header: t('page.production_cost_variance.quantity'),
                meta: {
                    headerLabel: t('page.production_cost_variance.quantity'),
                    numeric: true,
                },
                cell: ({ row }) => (
                    <div className="text-right text-xs tabular-nums">
                        <div>
                            {t('page.production_cost_variance.planned_qty')}:{' '}
                            {quantity(row.original.planned_qty)}
                        </div>
                        <div className="text-muted-foreground">
                            {t('page.production_cost_variance.actual_qty')}:{' '}
                            {quantity(row.original.actual_qty)}
                        </div>
                    </div>
                ),
            },
            {
                id: 'standard',
                header: t('page.production_cost_variance.standard'),
                meta: {
                    headerLabel: t('page.production_cost_variance.standard'),
                    numeric: true,
                },
                cell: ({ row }) => (
                    <CostBreakdown
                        material={row.original.standard_material_cost}
                        labor={row.original.standard_labor_cost}
                        overhead={row.original.standard_overhead_cost}
                        total={row.original.standard_total_cost}
                    />
                ),
            },
            {
                id: 'actual',
                header: t('page.production_cost_variance.actual'),
                meta: {
                    headerLabel: t('page.production_cost_variance.actual'),
                    numeric: true,
                },
                cell: ({ row }) => (
                    <CostBreakdown
                        material={row.original.actual_material_cost}
                        labor={row.original.actual_labor_cost}
                        overhead={row.original.actual_overhead_cost}
                        total={row.original.actual_total_cost}
                    />
                ),
            },
            {
                id: 'variance',
                header: t('page.production_cost_variance.variance'),
                meta: {
                    headerLabel: t('page.production_cost_variance.variance'),
                    numeric: true,
                },
                cell: ({ row }) => (
                    <CostBreakdown
                        material={row.original.material_variance}
                        labor={row.original.labor_variance}
                        overhead={row.original.overhead_variance}
                        total={row.original.total_variance}
                    />
                ),
            },
            {
                id: 'flag',
                header: t('page.production_cost_variance.flag'),
                meta: {
                    headerLabel: t('page.production_cost_variance.flag'),
                },
                cell: ({ row }) =>
                    row.original.is_unfavorable ? (
                        <Badge variant="destructive-soft">
                            {t('page.production_cost_variance.unfavorable')}
                        </Badge>
                    ) : (
                        <Badge variant="success">
                            {t('page.production_cost_variance.favorable')}
                        </Badge>
                    ),
            },
        ],
        [t],
    );

    return (
        <AppLayout>
            <Helmet>
                <title>{t('page.production_cost_variance.title')}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('page.production_cost_variance.title')}
                    description={t('page.production_cost_variance.description')}
                    meta={
                        query.data
                            ? t('page.production_cost_variance.period', {
                                  start: query.data.period.start_date,
                                  end: query.data.period.end_date,
                                  days: String(query.data.period.days),
                              })
                            : undefined
                    }
                />

                <div className="grid grid-cols-2 gap-3 lg:grid-cols-3 xl:grid-cols-6">
                    <KpiCard
                        title={t(
                            'page.production_cost_variance.summary_orders',
                        )}
                        icon={ClipboardList}
                        formattedValue={String(summary?.total_orders ?? 0)}
                        iconColor="text-primary"
                    />
                    <KpiCard
                        title={t(
                            'page.production_cost_variance.summary_unfavorable',
                        )}
                        icon={AlertTriangle}
                        formattedValue={String(
                            summary?.unfavorable_orders ?? 0,
                        )}
                        iconColor="text-warning"
                    />
                    <KpiCard
                        title={t(
                            'page.production_cost_variance.summary_standard',
                        )}
                        icon={Scale}
                        formattedValue={money(
                            summary?.total_standard_cost ?? '0',
                        )}
                        iconColor="text-info"
                    />
                    <KpiCard
                        title={t(
                            'page.production_cost_variance.summary_actual',
                        )}
                        icon={BadgeDollarSign}
                        formattedValue={money(
                            summary?.total_actual_cost ?? '0',
                        )}
                        iconColor="text-primary"
                    />
                    <KpiCard
                        title={t(
                            'page.production_cost_variance.summary_variance',
                        )}
                        icon={
                            Number(summary?.total_variance ?? '0') >= 0
                                ? TrendingUp
                                : TrendingDown
                        }
                        formattedValue={money(summary?.total_variance ?? '0')}
                        iconColor="text-warning"
                    />
                    <KpiCard
                        title={t(
                            'page.production_cost_variance.summary_variance_pct',
                        )}
                        icon={ChartNoAxesCombined}
                        formattedValue={`${summary?.variance_pct ?? '0.00'}%`}
                        iconColor="text-success"
                    />
                </div>

                <ManufacturingReportFilterBar
                    startDate={startDate}
                    endDate={endDate}
                    onStartChange={(value) => {
                        setStartDate(value);
                        table.setPage(1);
                    }}
                    onEndChange={(value) => {
                        setEndDate(value);
                        table.setPage(1);
                    }}
                    branchId={branchId}
                    onBranchChange={(value) => {
                        setBranchId(value);
                        table.setPage(1);
                    }}
                />

                {query.isError ? (
                    <ManufacturingErrorAlert
                        error={query.error}
                        onRetry={() => void query.refetch()}
                        title={t('page.production_cost_variance.load_error')}
                    />
                ) : null}

                {query.data?.assumptions.actual_labor ? (
                    <Alert>
                        <AlertTitle>
                            {t(
                                'page.production_cost_variance.assumptions_title',
                            )}
                        </AlertTitle>
                        <AlertDescription>
                            {t('page.production_cost_variance.labor_note')}
                        </AlertDescription>
                    </Alert>
                ) : null}

                <ManufacturingDataTable<ProductionCostVarianceRow>
                    columns={columns}
                    data={pagedRows}
                    meta={{
                        current_page: currentPage,
                        per_page: perPage,
                        total: totalRows,
                        last_page: lastPage,
                        from: from === 0 ? null : from,
                        to: to === 0 ? null : to,
                    }}
                    table={table}
                    isLoading={query.isLoading}
                    entityName={t('page.production_cost_variance.title')}
                    hideSearch
                    mobileLayout="table"
                    emptyState={
                        <ManufacturingEmptyState
                            title={t(
                                'page.production_cost_variance.empty_title',
                            )}
                            description={t(
                                'page.production_cost_variance.empty_description',
                            )}
                        />
                    }
                    onResetFilters={() => {
                        setStartDate(initialRange.start);
                        setEndDate(initialRange.end);
                        setBranchId('');
                        table.setPage(1);
                    }}
                />
            </div>
        </AppLayout>
    );
}
